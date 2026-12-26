<?php

declare(strict_types=1);

namespace App\Tests\IdentityAccess\Adapter\Http;

use App\IdentityAccess\Application\Port\AccessTokenIssuerPort;
use App\IdentityAccess\Application\Port\PasswordHashingPort;
use App\IdentityAccess\Application\Port\UserSessionRepositoryPort;
use App\IdentityAccess\Domain\Access\UserSession;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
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

    public function testClaimDisclosesNoHistoryAndOnlyOneAccountCanClaim(): void
    {
        $guest = $this->create();
        $id = $guest['id'];
        $this->request($this->candidate, 'POST', '/guests/'.$id.'/invitations', status: 404);
        $invitation = $this->invite($id);
        self::assertSame(['token', 'expiresAt'], array_keys($invitation));
        self::assertTrue((bool) $this->db->fetchOne("SELECT expires_at - created_at = INTERVAL '24 hours' FROM guest_invitation WHERE guest_id = ?", [$id]));
        $this->request($this->owner, 'POST', '/guest-invitations/claim', ['token' => $invitation['token']], 422);
        $claim = $this->claim($invitation['token']);
        self::assertSame(['claimId', 'verificationCode', 'expiresAt'], array_keys($claim));
        self::assertTrue(1 === preg_match('/\A[0-9]{6}\z/', $claim['verificationCode']));
        self::assertSame($invitation['expiresAt'], $claim['expiresAt']);
        self::assertSame('TOKEN_USED', $this->request($this->actor('Other'), 'POST', '/guest-invitations/claim', ['token' => $invitation['token']], 410)['error']['code']);
        self::assertSame('GUEST_CLAIM_PENDING', $this->request($this->owner, 'POST', '/guests/'.$id.'/invitations', status: 409)['error']['code']);
        $guest['invitationExpiresAt'] = $invitation['expiresAt'];
        $guest['pending'] = ['claimId' => $claim['claimId'], 'candidateName' => 'Candidate', 'expiresAt' => $claim['expiresAt']];
        self::assertSame([$guest], $this->request($this->owner, 'GET', '/guests')['items']);
        $this->request($this->candidate, 'GET', '/connects/'.$guest['connectId'], status: 404);
        $this->request($this->candidate, 'DELETE', '/guests/'.$id.'/invitation', status: 404);
        $this->request($this->candidate, 'POST', '/guests/'.$id.'/confirm', self::proof($claim), 404);
        self::assertSame(['status' => 'linked'], $this->confirm($id, $claim));
        self::assertSame([], $this->request($this->owner, 'GET', '/guests')['items']);
        self::assertSame($this->owner, $this->request($this->candidate, 'GET', '/connects/'.$guest['connectId'])['otherUser']['id']);
        self::assertSame($this->candidate, $this->db->fetchOne('SELECT merged_into_id FROM app_user WHERE id = ? AND NOT is_active', [$id]));
        self::assertTrue((bool) $this->db->fetchOne('SELECT verification_hash IS NULL AND confirmed_at IS NOT NULL FROM guest_invitation WHERE id = ?', [$claim['claimId']]));
        $this->confirm($id, $claim, 404);
        self::assertSame('TOKEN_USED', $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => $invitation['token']], 410)['error']['code']);
    }

    public function testRotationRevocationExpiryAndStaleConfirmation(): void
    {
        $id = $this->create()['id'];
        $old = $this->invite($id);
        $current = $this->invite($id);
        self::assertSame('TOKEN_INVALIDATED', $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => $old['token']], 410)['error']['code']);
        $claim = $this->claim($current['token']);
        $this->request($this->owner, 'DELETE', '/guests/'.$id.'/invitation', status: 204);
        $this->request($this->owner, 'DELETE', '/guests/'.$id.'/invitation', status: 204);
        $next = $this->claim($this->invite($id)['token']);
        self::assertSame('TOKEN_INVALIDATED', $this->confirm($id, $claim, 410)['error']['code']);
        $this->confirm($this->create('Other')['id'], $next, 404);
        $this->db->executeStatement("UPDATE guest_invitation SET created_at = date_trunc('second', now()) - INTERVAL '24 hours', expires_at = date_trunc('second', now()) WHERE id = ?", [$next['claimId']]);
        self::assertSame('TOKEN_EXPIRED', $this->confirm($id, $next, 410)['error']['code']);
        $expired = $this->request($this->owner, 'GET', '/guests')['items'][0];
        self::assertNull($expired['pending']);
        self::assertNull($expired['invitationExpiresAt']);
        $this->invite($id);
        $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => 'unknown'], 404);
    }

    public function testFiveFailedConfirmationsInvalidateTheClaim(): void
    {
        $id = $this->create()['id'];
        $claim = $this->claim($this->invite($id)['token']);
        $wrong = $claim;
        $wrong['verificationCode'] = '000000' === $claim['verificationCode'] ? '999999' : '000000';
        for ($i = 1; $i <= 4; ++$i) {
            self::assertSame('VALIDATION_ERROR', $this->confirm($id, $wrong, 422)['error']['code']);
            self::assertSame($i, (int) $this->db->fetchOne('SELECT failed_attempts FROM guest_invitation WHERE id = ?', [$claim['claimId']]));
        }
        self::assertSame('TOKEN_INVALIDATED', $this->confirm($id, $wrong, 410)['error']['code']);
        self::assertSame('TOKEN_INVALIDATED', $this->confirm($id, $claim, 410)['error']['code']);
        self::assertNull($this->request($this->owner, 'GET', '/guests')['items'][0]['pending']);
        $this->confirm($id, $this->claim($this->invite($id)['token']));
    }

    public function testUnknownTokensAreRateLimitedPerActor(): void
    {
        for ($i = 0; $i < 15; ++$i) {
            $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => 'unknown'], 404);
        }
        self::assertSame('RATE_LIMIT_EXCEEDED', $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => 'unknown'], 429)['error']['code']);
        self::assertTrue($this->client->getResponse()->headers->has('Retry-After'));
        $this->request($this->owner, 'POST', '/guest-invitations/claim', ['token' => 'unknown'], 404);
    }

    /** @return array<string,mixed> */
    private function invite(string $guest): array
    {
        return $this->request($this->owner, 'POST', '/guests/'.$guest.'/invitations');
    }

    /** @return array<string,mixed> */
    private function claim(string $token): array
    {
        return $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => $token]);
    }

    /**
     * @param array<string,mixed> $claim
     *
     * @return array<string,mixed>
     */
    private static function proof(array $claim): array
    {
        return ['claimId' => $claim['claimId'], 'verificationCode' => $claim['verificationCode']];
    }

    /**
     * @param array<string,mixed> $claim
     *
     * @return array<string,mixed>
     */
    private function confirm(string $guest, array $claim, int $status = 200): array
    {
        return $this->request($this->owner, 'POST', '/guests/'.$guest.'/confirm', self::proof($claim), $status);
    }

    public function testConflictsAreRejectedEvenForFormerParticipantsWithNoPair(): void
    {
        $first = $this->create()['id'];
        $this->db->insert('connect', [
            'id' => self::id(), 'first_user_id' => min($first, $this->candidate),
            'second_user_id' => max($first, $this->candidate), 'created_at' => '2026-10-01 00:00:00+00',
        ]);
        $direct = $this->claim($this->invite($first)['token']);
        self::assertSame('GUEST_CONFLICT', $this->confirm($first, $direct, 409)['error']['code']);

        $second = $this->create()['id'];
        $expense = $this->request($this->owner, 'POST', '/debts', [
            'title' => 'Private dinner', 'totalAmount' => 3000, 'payerId' => $second,
            'participantIds' => [$this->owner], 'includePayerInSplit' => false,
        ], 201, self::id());
        $this->db->insert('debt_participant', [
            'id' => self::id(), 'debt_id' => $expense['id'], 'user_id' => $this->candidate,
            'created_at' => '2026-10-01 00:00:00+00', 'is_deleted' => 'true',
        ]);
        $historical = $this->claim($this->invite($second)['token']);
        $failure = $this->confirm($second, $historical, 409);
        self::assertSame('GUEST_CONFLICT', $failure['error']['code']);
        self::assertArrayNotHasKey('details', $failure['error']);
        self::assertSame($second, $this->db->fetchOne('SELECT payer_id FROM debt WHERE id = ?', [$expense['id']]));
        self::assertCount(2, $this->request($this->owner, 'GET', '/guests')['items']);
        $third = $this->create()['id'];
        $this->confirm($third, $this->claim($this->invite($third)['token']));
    }

    public function testContentionAndInterruptedTransferLeaveBothFinanceAndClaimUnchanged(): void
    {
        $guest = $this->create()['id'];
        $expense = $this->request($this->owner, 'POST', '/debts', [
            'title' => 'Dinner', 'totalAmount' => 3000, 'payerId' => $guest,
            'participantIds' => [$this->owner], 'includePayerInSplit' => true,
        ], 201, self::id());
        $claim = $this->claim($this->invite($guest)['token']);
        $writer = DriverManager::getConnection($this->db->getParams());
        $writer->beginTransaction();
        try {
            $writer->executeStatement('LOCK TABLE transfer IN ROW SHARE MODE');
            self::assertSame('MERGE_BUSY', $this->confirm($guest, $claim, 409)['error']['code']);
        } finally {
            $writer->rollBack();
            $writer->close();
        }

        $this->db->executeStatement(<<<'SQL'
            CREATE FUNCTION equo_test_interrupt_guest_link() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                RAISE EXCEPTION 'Forced test failure';
            END
            $$
            SQL);
        $this->db->executeStatement(<<<'SQL'
            CREATE TRIGGER equo_test_interrupt_guest_link BEFORE UPDATE ON connect
            FOR EACH ROW EXECUTE FUNCTION equo_test_interrupt_guest_link()
            SQL);
        self::assertSame('INTERNAL_SERVER_ERROR', $this->confirm($guest, $claim, 500)['error']['code']);
        self::assertSame($guest, $this->db->fetchOne('SELECT payer_id FROM debt WHERE id = ? AND version = 1', [$expense['id']]));
        self::assertSame($guest, $this->db->fetchOne('SELECT sender_id FROM transfer WHERE debt_id = ?', [$expense['id']]));
        self::assertSame($claim['claimId'], $this->request($this->owner, 'GET', '/guests')['items'][0]['pending']['claimId']);
        $this->db->executeStatement('DROP TRIGGER equo_test_interrupt_guest_link ON connect');
        $this->confirm($guest, $claim);
        self::assertSame($this->candidate, $this->db->fetchOne('SELECT payer_id FROM debt WHERE id = ? AND version > 1', [$expense['id']]));
        self::assertSame($this->candidate, $this->db->fetchOne('SELECT sender_id FROM transfer WHERE debt_id = ?', [$expense['id']]));
    }

    public function testDeactivatingEitherSideRevokesTheClaimPermanently(): void
    {
        $password = 'Correct password!';
        $hash = self::getContainer()->get(PasswordHashingPort::class)->hash($password);
        $this->db->update('app_user', ['password_hash' => $hash], ['id' => $this->candidate]);
        $this->db->update('app_user', ['password_hash' => $hash], ['id' => $this->owner]);
        $guest = $this->create()['id'];
        $claim = $this->claim($this->invite($guest)['token']);
        $this->request($this->candidate, 'POST', '/account/deactivate', ['currentPassword' => $password], 204);
        $this->db->update('app_user', ['is_active' => 'true'], ['id' => $this->candidate]);
        self::assertSame('TOKEN_INVALIDATED', $this->confirm($guest, $claim, 410)['error']['code']);
        $token = $this->invite($guest)['token'];
        $this->request($this->owner, 'POST', '/account/deactivate', ['currentPassword' => $password], 204);
        $this->db->update('app_user', ['is_active' => 'true'], ['id' => $this->owner]);
        $result = $this->request($this->actor('Another'), 'POST', '/guest-invitations/claim', ['token' => $token], 410);
        self::assertSame('TOKEN_INVALIDATED', $result['error']['code']);
    }

    public function testOrdinaryMergeMovesGuestOwnershipAndInvalidatesOutstandingInvitations(): void
    {
        $primary = $this->actor('Primary');
        $guest = $this->create()['id'];
        $this->claim($this->invite($guest)['token']);
        $second = $this->request($primary, 'POST', '/guests', ['name' => 'Another guest'], 201, self::id());
        $token = $this->request($primary, 'POST', '/guests/'.$second['id'].'/invitations')['token'];

        $this->db->update('app_user', ['telegram_id' => 4294967298], ['id' => $this->owner]);
        $session = $this->db->fetchOne('SELECT id FROM user_session WHERE user_id = ?', [$primary]);
        $this->db->insert('user_action_token', [
            'id' => self::id(), 'user_id' => $primary, 'token_hash' => self::id(), 'purpose' => 'MERGE_ACCOUNT',
            'created_at' => (new DateTimeImmutable())->format(DATE_ATOM),
            'expires_at' => (new DateTimeImmutable('+10 minutes'))->format(DATE_ATOM),
            'payload' => json_encode([
                'sessionId' => $session, 'mode' => 'link_telegram', 'targetId' => $this->owner, 'telegramId' => 4294967298,
            ], JSON_THROW_ON_ERROR),
        ]);
        $preview = $this->request($primary, 'GET', '/account/credentials/merge');
        $this->request($primary, 'POST', '/account/credentials/merge/confirm', ['version' => $preview['version']]);
        $guests = $this->request($primary, 'GET', '/guests')['items'];
        self::assertEqualsCanonicalizing([$guest, $second['id']], array_column($guests, 'id'));
        self::assertSame([null, null], array_column($guests, 'pending'));
        self::assertSame([null, null], array_column($guests, 'invitationExpiresAt'));
        self::assertSame('TOKEN_INVALIDATED', $this->request($this->candidate, 'POST', '/guest-invitations/claim', ['token' => $token], 410)['error']['code']);
        $this->request($primary, 'POST', '/guests/'.$guest.'/invitations');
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
