<?php

declare(strict_types=1);

namespace App\Tests\IdentityAccess\Adapter\Http;

use App\IdentityAccess\Application\Port\AccessTokenIssuerPort;
use App\IdentityAccess\Application\Port\UserSessionRepositoryPort;
use App\IdentityAccess\Domain\Access\UserSession;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class GuestHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private string $owner;
    private string $candidate;
    /** @var array<string,string> */
    private array $actors = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        foreach ([
            'EQUO_JWT_SIGNING_KEY_VERSION' => 'v1',
            'EQUO_JWT_SIGNING_PRIVATE_KEY' => base64_encode($pem),
            'EQUO_JWT_PUBLIC_KEY_RING' => json_encode(['v1' => base64_encode($details['key'])], JSON_THROW_ON_ERROR),
            'EQUO_JWT_ISSUER' => 'https://equo.test',
            'EQUO_JWT_AUDIENCE' => 'equo-api',
        ] as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->db->beginTransaction();
        $this->owner = $this->actor('Owner');
        $this->candidate = $this->actor('Candidate');
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        parent::tearDown();
    }

    public function testCreationIsPrivateAndIdempotentPerOwner(): void
    {
        $key = self::id();
        $guest = $this->create("　Борис \n", $key);
        self::assertSame(['id', 'name', 'connectId', 'invitationExpiresAt', 'pending'], array_keys($guest));
        self::assertSame('Борис', $guest['name']);
        self::assertNull($guest['invitationExpiresAt']);
        self::assertNull($guest['pending']);
        self::assertEquals($guest, $this->create('Борис', $key));
        self::assertSame([$guest], $this->request($this->owner, 'GET', '/guests')['items']);
        self::assertSame([], $this->request($this->candidate, 'GET', '/guests')['items']);
        self::assertSame($guest['id'], $this->request($this->owner, 'GET', '/connects/'.$guest['connectId'])['otherUser']['id']);
        $other = $this->request($this->candidate, 'POST', '/guests', ['name' => 'Борис'], 201, $key);
        self::assertNotSame($guest['id'], $other['id']);
        self::assertSame('IDEMPOTENCY_KEY_REUSED', $this->request($this->owner, 'POST', '/guests', ['name' => 'Other'], 409, $key)['error']['code']);
    }

    public function testCreationValidatesNameAndResistsOwnerSpoofing(): void
    {
        foreach ([' 　', str_repeat('я', 101), "a\0b"] as $name) {
            $this->request($this->owner, 'POST', '/guests', ['name' => $name], 422, self::id());
        }
        self::assertSame('IDEMPOTENCY_KEY_REQUIRED', $this->request($this->owner, 'POST', '/guests', ['name' => 'A'], 400)['error']['code']);
        $this->request($this->owner, 'POST', '/guests', ['name' => 'A', 'ownerId' => $this->candidate], 400, self::id());
        self::assertSame([], $this->request($this->owner, 'GET', '/guests')['items']);
        self::assertSame(str_repeat('я', 100), $this->create(str_repeat('я', 100))['name']);
    }

    public function testGuestCannotAuthenticateOrReceiveSession(): void
    {
        $guest = $this->create()['id'];
        $this->request(null, 'GET', '/guests', status: 401);
        $this->actors[$guest] = self::getContainer()->get(AccessTokenIssuerPort::class)->issue($guest)->accessToken;
        $this->request($guest, 'GET', '/me', status: 401);
        $this->request($guest, 'POST', '/guests', ['name' => 'Child'], 401, self::id());
        $this->db->executeStatement('UPDATE user_session SET revoked_at = now() WHERE user_id = ?', [$this->owner]);
        $this->request($this->owner, 'GET', '/guests', status: 401);
        $this->expectException(RuntimeException::class);
        self::getContainer()->get(UserSessionRepositoryPort::class)->add(
            UserSession::create(self::id(), $guest, 'sha256:'.str_repeat('a', 64), new DateTimeImmutable()),
        );
    }

    public function testGuestCannotAcquireSignInCredentials(): void
    {
        $guest = $this->create()['id'];
        $this->expectException(DriverException::class);
        $this->db->update('app_user', ['telegram_id' => 321123], ['id' => $guest]);
    }

    private static function id(): string
    {
        return Uuid::v4()->toRfc4122();
    }

    private function actor(string $name): string
    {
        $id = self::id();
        $session = self::id();
        $this->db->insert('app_user', [
            'id' => $id, 'name' => $name, 'email' => $id.'@example.test', 'password_hash' => 'test-only',
            'is_active' => 'true', 'created_at' => '2026-10-01 00:00:00+00',
        ]);
        $this->db->insert('user_session', [
            'id' => $session, 'user_id' => $id, 'refresh_token_hash' => self::id(),
            'created_at' => '2026-10-01 00:00:00+00', 'expires_at' => '2099-01-01 00:00:00+00',
        ]);
        $this->actors[$id] = self::getContainer()->get(AccessTokenIssuerPort::class)->issue($id, $session)->accessToken;

        return $id;
    }

    /** @return array<string,mixed> */
    private function create(string $name = 'Guest', ?string $key = null): array
    {
        return $this->request($this->owner, 'POST', '/guests', ['name' => $name], 201, $key ?? self::id());
    }

    /**
     * @param array<string,mixed>|null $payload
     *
     * @return array<string,mixed>
     */
    private function request(?string $actor, string $method, string $path, ?array $payload = null, int $status = 200, ?string $key = null): array
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if (null !== $actor) {
            $headers['HTTP_AUTHORIZATION'] = 'Bearer '.$this->actors[$actor];
        }
        if (null !== $key) {
            $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        $this->client->request($method, '/api/v1'.$path, server: $headers, content: null === $payload ? null : json_encode($payload, JSON_THROW_ON_ERROR));
        $response = $this->client->getResponse();
        self::assertSame($status, $response->getStatusCode(), $method.' '.$path);
        if (str_starts_with($path, '/guest')) {
            self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
            self::assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        }

        return 204 === $status ? [] : json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
