<?php

declare(strict_types=1);

namespace App\Tests\Debts\Adapter\Http;

use App\Debts\Adapter\Persistence\Doctrine\DoctrineReceiptStorage;
use App\IdentityAccess\Application\Port\AccessTokenIssuerPort;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class DebtUpdateHttpTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    /** @var list<string> */ private array $users = [];
    /** @var list<string> */ private array $access = [];

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        self::assertTrue(openssl_pkey_export($key, $pem));
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);
        self::assertIsString($details['key']);
        foreach (['EQUO_JWT_SIGNING_KEY_VERSION' => 'v1', 'EQUO_JWT_SIGNING_PRIVATE_KEY' => base64_encode($pem), 'EQUO_JWT_PUBLIC_KEY_RING' => json_encode(['v1' => base64_encode($details['key'])], JSON_THROW_ON_ERROR), 'EQUO_JWT_ISSUER' => 'https://equo.test', 'EQUO_JWT_AUDIENCE' => 'equo-api'] as $name => $value) {
            putenv($name.'='.$value);
            $_ENV[$name] = $_SERVER[$name] = $value;
        }
        $this->client = self::createClient();
        $this->client->disableReboot();
        $c = self::getContainer();
        $this->db = $c->get(Connection::class);
        $this->db->beginTransaction();
        for ($n = 0; $n < 4; ++$n) {
            $id = Uuid::v4()->toRfc4122();
            $this->users[] = $id;
            $this->db->insert('app_user', ['id' => $id, 'name' => 'Financial person '.$n, 'email' => $id.'@example.test', 'password_hash' => 'test-only', 'is_active' => 1, 'created_at' => '2026-10-01 00:00:00+00']);
            $this->access[] = $c->get(AccessTokenIssuerPort::class)->issue($id)->accessToken;
        }
        foreach ([1, 2] as $n) {
            $pair = [$this->users[0], $this->users[$n]];
            sort($pair);
            $this->db->insert('connect', ['id' => Uuid::v4()->toRfc4122(), 'first_user_id' => $pair[0], 'second_user_id' => $pair[1], 'created_at' => '2026-10-01 00:00:00+00']);
        }
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        } parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function command(): array
    {
        return ['title' => 'Dinner', 'description' => null, 'totalAmount' => 1001, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1], $this->users[2]], 'includePayerInSplit' => true];
    }

    /** @param array<string,mixed>|null $body */
    private function request(string $method, string $path, ?int $user = 0, ?array $body = null, ?string $key = null, ?string $etag = null): void
    {
        $headers = null === $user ? [] : ['HTTP_AUTHORIZATION' => 'Bearer '.$this->access[$user]];
        if (null !== $body) {
            $headers['CONTENT_TYPE'] = 'application/json';
        }
        if (null !== $key) {
            $headers['HTTP_IDEMPOTENCY_KEY'] = $key;
        }
        if (null !== $etag) {
            $headers['HTTP_IF_MATCH'] = $etag;
        }
        $this->client->request($method, $path, server: $headers, content: null === $body ? null : json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string,mixed> */
    private function body(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function failure(int $status, string $code): void
    {
        self::assertResponseStatusCodeSame($status);
        self::assertSame($code, $this->body()['error']['code']);
        self::assertResponseHasHeader('X-Request-Id');
    }

    /** @return array<string,mixed> */
    private function create(): array
    {
        $this->request('POST', '/api/v1/debts', 0, $this->command(), Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);

        return $this->body();
    }

    /** @return array<string,mixed> */
    private function updateBody(): array
    {
        return ['title' => 'Updated dinner', 'description' => 'New description', 'totalAmount' => 1201, 'participantIds' => [$this->users[1]], 'includePayerInSplit' => false];
    }

    /** @return array<string,mixed> */
    private function tickets(): array
    {
        [$author, $payer, $vera] = $this->users;

        return [
            'title' => 'Tickets', 'totalAmount' => 9000, 'currency' => 'EUR',
            'payers' => [['userId' => $payer, 'amount' => 3000], ['userId' => $author, 'amount' => 6000]],
            'participantIds' => [$author, $vera],
        ];
    }

    public function testPayerModeRejectsMixedOrInvalidInputsAndProtectsReplayAndVersions(): void
    {
        [$author, $payer, $vera, $unavailable] = $this->users;
        $valid = $this->tickets();
        $key = Uuid::v4()->toRfc4122();
        $payers = $valid['payers'];
        foreach ([
            ['payerId' => $author], ['includePayerInSplit' => false], ['payers' => []], ['payers' => null],
            ['payers' => [[...$payers[0], 'currency' => 'EUR'], $payers[1]]],
            ['payers' => [[...$payers[0], 'amount' => '3000'], $payers[1]]],
            ['payers' => [[...$payers[0], 'amount' => 3001], $payers[1]]],
            ['payers' => [[...$payers[0], 'userId' => strtoupper($author)], $payers[1]]],
            ['payers' => [[...$payers[0], 'userId' => $unavailable], $payers[1]]],
            ['participantIds' => [$author, $vera, $author]],
            ['payers' => [['userId' => $author, 'amount' => 9000]], 'participantIds' => [$author]],
            ['payers' => [['userId' => $payer, 'amount' => 9000]], 'participantIds' => [$vera]],
        ] as $bad) {
            $this->request('POST', '/api/v1/debts', 0, [...$valid, ...$bad], $key);
            self::assertResponseStatusCodeSame(422);
        }
        $this->request('POST', '/api/v1/debts', 0, $valid, $key);
        self::assertResponseStatusCodeSame(201);
        $initial = $this->body();
        $path = '/api/v1/debts/'.$initial['id'];
        $this->request('POST', '/api/v1/debts', 0, $valid, $key);
        self::assertResponseStatusCodeSame(201);
        self::assertEquals($initial, $this->body());
        $next = [...$valid, 'payers' => array_reverse($payers)];
        $this->request('POST', '/api/v1/debts', 0, $next, $key);
        self::assertResponseStatusCodeSame(409);
        $this->request('PUT', $path, 0, $this->updateBody(), etag: '"1"');
        self::assertResponseStatusCodeSame(422);
        $this->request('PUT', $path, 1, $next, etag: '"1"');
        $this->failure(403, 'FORBIDDEN');
        $this->request('PUT', $path, 3, $next, etag: '"1"');
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('PUT', $path, 0, $next);
        $this->failure(428, 'PRECONDITION_REQUIRED');
        $this->request('PUT', $path, 0, $next, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame($author, $this->body()['payer']['id']);
        self::assertTrue($this->body()['includePayerInSplit']);
        self::assertSame(2, $this->body()['version']);
        $this->request('PUT', $path, 0, $next, etag: '"2"');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->body()['version']);
        $this->request('PUT', $path, 0, $next, etag: '"1"');
        $this->failure(409, 'VERSION_CONFLICT');
    }

    public function testOutsidePayerReplacementPreservesTheReceiptAndLimitsAccessToEachPair(): void
    {
        [$author, $boris, $vera, $gleb] = $this->users;
        $image = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/water-1.png'));
        $storage = new DoctrineReceiptStorage($this->db);
        $upload = $storage->prepare($author, Uuid::v4()->toRfc4122(), [$image]);
        $receipt = ['uploadId' => $upload, 'discount' => 1000, 'remainder' => [], 'lines' => [
            ['name' => 'Tickets', 'quantity' => '2', 'amount' => 10000, 'method' => 'parts', 'assignments' => [$author => 1, $vera => 1]],
        ]];
        $command = [...$this->tickets(), 'receipt' => $receipt];
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $id = $this->body()['id'];
        $path = '/api/v1/debts/'.$id;
        self::assertSame(4500, $this->body()['shareAmount']);
        self::assertFalse($this->body()['includePayerInSplit']);
        self::assertSame(2, $this->body()['participantCount']);
        self::assertSame([3000, 6000], array_column($this->body()['payers'], 'amount'));
        $pairs = array_column($this->body()['obligations'], null, 'creditorId');
        self::assertSame(1500, $pairs[$author]['amount']);
        self::assertSame(3000, $pairs[$boris]['amount']);
        self::assertNull($pairs[$boris]['transferId']);
        self::assertNull($pairs[$boris]['connectId']);
        $this->request('GET', $path, 1);
        self::assertResponseIsSuccessful();
        self::assertFalse($this->body()['canEdit']);
        self::assertArrayNotHasKey('method', $this->body()['receipt']['lines'][0]);
        $pairs = array_column($this->body()['obligations'], null, 'creditorId');
        self::assertIsString($pairs[$boris]['transferId']);
        self::assertIsString($pairs[$boris]['connectId']);
        self::assertNull($pairs[$author]['transferId']);
        $this->request('GET', '/api/v1/debts?status=active', 1);
        self::assertSame($id, $this->body()['items'][0]['id']);
        self::assertSame([null, null], array_column($this->body()['items'][0]['payers'], 'connectId'));
        $this->request('GET', $path.'/photos/1', 1);
        self::assertSame($image, $this->body()['image']);
        $this->request('GET', $path.'/photos/1', 3);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');

        $this->db->insert('connect', ['id' => Uuid::v4()->toRfc4122(), 'first_user_id' => min($author, $gleb), 'second_user_id' => max($author, $gleb), 'created_at' => '2026-10-01 00:00:00+00']);
        $command['payers'][0]['userId'] = $gleb;
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame($upload, $this->body()['receipt']['uploadId']);
        self::assertSame(3000, array_column($this->body()['obligations'], 'remainingAmount', 'creditorId')[$gleb]);
        $this->request('GET', $path, 1);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', $path.'/photos/1', 1);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debts', 1);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', $path.'/photos/1', 3);
        self::assertSame($image, $this->body()['image']);
        $this->db->update('app_user', ['is_active' => false], ['id' => $gleb], ['is_active' => 'boolean']);
        $this->request('DELETE', $path.'/photos/1', 0, etag: '"2"');
        self::assertResponseStatusCodeSame(204);
        $this->request('DELETE', $path, 0, etag: '"3"');
        self::assertResponseStatusCodeSame(204);
        $this->db->update('app_user', ['is_active' => true], ['id' => $gleb], ['is_active' => 'boolean']);
        $this->request('GET', $path, 3);
        self::assertTrue($this->body()['isDeleted']);
        self::assertFalse($this->body()['canEdit']);
        self::assertSame([], $this->body()['obligations']);
        self::assertSame([], $this->body()['receipt']['photos']);
    }

    public function testLegacyPaymentFollowsTheOriginalPairWhenSwitchingPayerModes(): void
    {
        [$anna, $boris, $vera] = $this->users;
        $this->request('POST', '/api/v1/debts', 0, [...$this->command(), 'totalAmount' => 12000], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $legacy = $this->body();
        self::assertArrayNotHasKey('payers', $legacy);
        self::assertArrayNotHasKey('obligations', $legacy);
        $path = '/api/v1/debts/'.$legacy['id'];
        $share = array_values(array_filter($legacy['participants'], static fn (array $p): bool => $p['user']['id'] === $vera))[0];
        $payment = ['senderId' => $vera, 'receiverId' => $anna, 'relatedTransferId' => $share['transferId'], 'amount' => 3500];
        $this->request('POST', '/api/v1/connects/'.$share['connectId'].'/transfers', 2, $payment, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $paymentId = $this->body()['id'];
        $rate = $this->body()['settlementRate'];
        $data = [
            'title' => 'Dinner', 'totalAmount' => 12000, 'participantIds' => [$anna, $boris, $vera],
            'payers' => [['userId' => $anna, 'amount' => 7000], ['userId' => $boris, 'amount' => 5000]],
        ];
        $this->request('PUT', $path, 0, $data, etag: '"1"');
        self::assertResponseIsSuccessful();
        $pairs = array_column($this->body()['obligations'], null, 'creditorId');
        self::assertSame($share['transferId'], $pairs[$anna]['transferId']);
        self::assertSame(0, $pairs[$anna]['remainingAmount']);
        self::assertSame(1000, $pairs[$boris]['remainingAmount']);
        $this->request('GET', '/api/v1/transfers/'.$paymentId, 2);
        self::assertSame(500, $this->body()['excessAmount']);
        $data['payers'] = [['userId' => $anna, 'amount' => 12000]];
        $this->request('PUT', $path, 0, $data, etag: '"2"');
        self::assertResponseIsSuccessful();
        $pairs = array_column($this->body()['obligations'], null, 'debtorId');
        self::assertSame($share['transferId'], $pairs[$vera]['transferId']);
        self::assertSame(500, $pairs[$vera]['remainingAmount']);
        self::assertSame(4000, $pairs[$boris]['remainingAmount']);
        $this->request('GET', '/api/v1/transfers/'.$paymentId, 2);
        self::assertSame(3500, $this->body()['creditedAmount']);
        self::assertSame($rate, $this->body()['settlementRate']);
    }

    public function testExistingInactivePayerCanBeCorrectedAndRemovedButNotReassigned(): void
    {
        [$author, $boris] = $this->users;
        $data = $this->tickets();
        $data['participantIds'][] = $boris;
        $this->request('POST', '/api/v1/debts', 0, $data, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        $this->db->update('app_user', ['is_active' => false], ['id' => $boris], ['is_active' => 'boolean']);
        $this->request('GET', $path);
        self::assertTrue($this->body()['canEdit']);
        $data['payers'][0]['amount'] = 4500;
        $data['payers'][1]['amount'] = 4500;
        $this->request('PUT', $path, 0, $data, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame(1500, array_column($this->body()['obligations'], 'remainingAmount', 'creditorId')[$boris]);
        $one = [...$data, 'payers' => [['userId' => $author, 'amount' => 9000]]];
        $this->request('PUT', $path, 0, $one, etag: '"2"');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $this->body()['payers']);
        self::assertCount(3, $this->body()['participants']);
        $this->request('PUT', $path, 0, $data, etag: '"3"');
        $this->failure(409, 'INACTIVE_USER');
        $this->db->update('app_user', ['is_active' => true], ['id' => $boris], ['is_active' => 'boolean']);
        $this->request('GET', $path, 1);
        self::assertSame(3, $this->body()['version']);
        $this->request('PUT', $path, 0, $data, etag: '"3"');
        self::assertResponseIsSuccessful();
    }

    public function testChangingSplitPreservesTheVersionedHistoryAndValidatesPercentRemoval(): void
    {
        [$author, $boris, $vera] = $this->users;
        $command = array_replace($this->command(), ['totalAmount' => 6000, 'split' => ['method' => 'parts', 'values' => [$author => 1, $boris => 2, $vera => 3]]]);
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        unset($command['payerId']);
        $invalid = array_replace($command, ['participantIds' => [$boris, $vera, $vera], 'split' => ['method' => 'parts', 'values' => [$author => 1, $boris => 2, $vera => 0]]]);
        $this->request('PUT', $path, 0, $invalid, etag: '"1"');
        $this->failure(422, 'INVALID_PARTICIPANT');
        $command['participantIds'] = [$boris];
        unset($command['split']['values'][$vera]);
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseIsSuccessful();
        $byUser = array_column(array_column($this->body()['participants'], 'user'), 'id');
        self::assertEqualsCanonicalizing([$author, $boris], $byUser);
        self::assertEqualsCanonicalizing([2000, 4000], array_column($this->body()['participants'], 'shareAmount'));
        $this->request('GET', $path, 2);
        self::assertResponseStatusCodeSame(404);

        $command['split'] = ['method' => 'percent', 'values' => [$author => 50, $boris => 30]];
        $this->request('PUT', $path, 0, $command, etag: '"2"');
        self::assertResponseStatusCodeSame(422);
        $this->request('GET', $path);
        self::assertSame(2, $this->body()['version']);
        self::assertSame('parts', $this->body()['split']['method']);
        self::assertEqualsCanonicalizing([2000, 4000], array_column($this->body()['participants'], 'shareAmount'));

        $command['split']['values'][$author] = 70;
        $this->request('PUT', $path, 0, $command, etag: '"2"');
        self::assertResponseIsSuccessful();
        self::assertEqualsCanonicalizing([4200, 1800], array_column($this->body()['participants'], 'shareAmount'));
        $transfer = array_values(array_filter(array_column($this->body()['participants'], 'transferId')))[0];
        $transferVersion = $this->db->fetchOne('SELECT version FROM transfer WHERE id=?', [$transfer]);

        $command['split'] = ['method' => 'exact', 'values' => [$author => 4200, $boris => 1800]];
        $this->request('PUT', $path, 0, $command, etag: '"3"');
        self::assertResponseIsSuccessful();
        self::assertSame(4, $this->body()['version']);
        self::assertSame('exact', $this->body()['split']['method']);
        self::assertSame($transferVersion, $this->db->fetchOne('SELECT version FROM transfer WHERE id=?', [$transfer]));
        $this->request('PUT', $path, 0, $command, etag: '"3"');
        $this->failure(409, 'VERSION_CONFLICT');

        $command['title'] = 'Renamed';
        $this->request('PUT', $path, 0, $command, etag: '"4"');
        self::assertResponseIsSuccessful();
        self::assertSame('Renamed', $this->body()['title']);
        self::assertSame($transferVersion, $this->db->fetchOne('SELECT version FROM transfer WHERE id=?', [$transfer]));
    }

    public function testReceiptPartRemovalReusesTheRemainingWeights(): void
    {
        [$author, $boris, $vera] = $this->users;
        $receipt = ['uploadId' => null, 'discount' => 0, 'remainder' => [], 'lines' => [
            ['name' => 'Pizza', 'quantity' => '1', 'amount' => 1200, 'method' => 'parts', 'assignments' => [$author => 1, $boris => 1, $vera => 2]],
        ]];
        $command = array_replace($this->command(), ['totalAmount' => 1200, 'currency' => 'EUR', 'receipt' => $receipt]);
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        unset($command['payerId'], $command['receipt']['lines'][0]['assignments'][$vera]);
        $command['participantIds'] = [$boris];
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame(600, $this->body()['shareAmount']);
        $this->request('GET', $path, 2);
        self::assertResponseStatusCodeSame(404);
    }

    public function testUpdateExcludesAndRestoresOriginalRowsAndBothReadModels(): void
    {
        $initial = $this->create();
        $excluded = array_values(array_filter($initial['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[2]))[0];
        $originalTransfer = $this->db->fetchAssociative('SELECT * FROM transfer WHERE id=?', [$excluded['transferId']]);
        self::assertIsArray($originalTransfer);
        $path = '/api/v1/debts/'.$initial['id'];
        $command = $this->updateBody();
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"2"');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $updated = $this->body();
        self::assertSame(1201, $updated['shareAmount']);
        self::assertSame(1, $updated['participantCount']);
        self::assertFalse($updated['includePayerInSplit']);
        self::assertSame($this->users[0], $updated['payer']['id']);
        $this->request('GET', $path, 2);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/transfers/'.$excluded['transferId'], 2);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->body()['isDeleted']);
        self::assertSame(['id' => $initial['id'], 'isAccessible' => false], $this->body()['debtReference']);
        $this->request('GET', '/api/v1/connects/'.$originalTransfer['connect_id'], 2);
        self::assertSame(0, $this->body()['balanceAmount']);
        $command['participantIds'][] = $this->users[2];
        $command['includePayerInSplit'] = true;
        $this->request('PUT', $path, 0, $command, etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"3"');
        $restored = $this->body();
        self::assertSame(401, $restored['shareAmount']);
        $restoredP = array_values(array_filter($restored['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[2]))[0];
        self::assertSame($excluded['debtParticipantId'], $restoredP['debtParticipantId']);
        self::assertSame($excluded['transferId'], $restoredP['transferId']);
        self::assertSame($originalTransfer['created_at'], $this->db->fetchOne('SELECT created_at FROM transfer WHERE id=?', [$excluded['transferId']]));
        $this->request('GET', '/api/v1/transfers/'.$excluded['transferId'], 2);
        self::assertFalse($this->body()['isDeleted']);
        self::assertResponseHeaderSame('ETag', '"3"');
        foreach ([0 => 401, 2 => -401] as $viewer => $balance) {
            $this->request('GET', '/api/v1/connects/'.$originalTransfer['connect_id'], $viewer);
            self::assertSame($balance, $this->body()['balanceAmount']);
        }
        $this->request('GET', $path, 2);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"3"');
        self::assertSame(3, $this->body()['participantCount']);
    }

    public function testNoOpKeepsEtagAndStaleUpdateDoesNotOverwrite(): void
    {
        $initial = $this->create();
        $command = $this->command();
        unset($command['payerId']);
        $path = '/api/v1/debts/'.$initial['id'];
        $this->request('GET', $path);
        self::assertResponseHeaderSame('ETag', '"1"');
        $read = $this->body();
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"1"');
        self::assertEquals($read, $this->body());
        $changed = $this->updateBody();
        $this->request('PUT', $path, 0, $changed, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"2"');
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        $this->failure(409, 'VERSION_CONFLICT');
        self::assertSame(['expectedVersion' => 1, 'actualVersion' => 2], $this->body()['error']['details']);
        $this->request('GET', $path);
        self::assertResponseHeaderSame('ETag', '"2"');
        self::assertSame(1201, $this->body()['totalAmount']);
        self::assertSame(2, $this->body()['version']);
    }

    public function testAclFrozenDeletedAndAuthorCannotExcludeSelf(): void
    {
        $initial = $this->create();
        $path = '/api/v1/debts/'.$initial['id'];
        $this->request('PUT', $path, 1, $this->updateBody(), etag: '"1"');
        $this->failure(403, 'FORBIDDEN');
        $hiddenDebtError = null;
        foreach ([$path, '/api/v1/debts/'.Uuid::v4()->toRfc4122(), '/api/v1/debts/invalid'] as $route) {
            $this->request('PUT', $route, 3, $this->updateBody(), etag: '"99"');
            $this->failure(404, 'DEBT_NOT_AVAILABLE');
            $error = $this->body()['error'];
            self::assertArrayNotHasKey('details', $error);
            if (null !== $hiddenDebtError) {
                self::assertSame($hiddenDebtError['code'], $error['code']);
                self::assertSame($hiddenDebtError['message'], $error['message']);
            }
            $hiddenDebtError = $error;
            self::assertStringNotContainsString('Dinner', (string) $this->client->getResponse()->getContent());
        }
        $otherPayer = $this->command();
        $otherPayer['payerId'] = $this->users[1];
        $otherPayer['participantIds'] = [$this->users[0], $this->users[2]];
        $this->request('POST', '/api/v1/debts', 0, $otherPayer, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $other = $this->body();
        $invalid = $this->updateBody();
        $invalid['participantIds'] = [$this->users[2]];
        $this->request('PUT', '/api/v1/debts/'.$other['id'], 0, $invalid, etag: '"1"');
        $this->failure(422, 'INVALID_PARTICIPANT');
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[1]]);
        $this->request('PUT', '/api/v1/debts/'.$other['id'], 0, $invalid, etag: '"1"');
        $this->failure(409, 'DEBT_FROZEN');
        $this->db->executeStatement('UPDATE debt SET is_deleted=true WHERE id=?', [$initial['id']]);
        $this->request('PUT', $path, 0, $this->updateBody(), etag: '"1"');
        $this->failure(409, 'DEBT_DELETED');
    }

    #[DataProvider('badHeaders')]
    public function testStrictRequiredIfMatch(?string $etag, int $status, string $code): void
    {
        $initial = $this->create();
        $this->request('PUT', '/api/v1/debts/'.$initial['id'], 0, $this->updateBody(), etag: $etag);
        $this->failure($status, $code);
        self::assertSame(1, (int) $this->db->fetchOne('SELECT version FROM debt WHERE id=?', [$initial['id']]));
    }

    /** @return iterable<array{?string,int,string}> */
    public static function badHeaders(): iterable
    {
        yield [null, 428, 'PRECONDITION_REQUIRED'];
        yield ['', 428, 'PRECONDITION_REQUIRED'];
        foreach (['1', 'W/"1"', '*', '"1","2"', '"0"', '"01"', '"2147483648"', '"1" garbage'] as $header) {
            yield [$header, 400, 'INVALID_REQUEST'];
        }
    }

    #[DataProvider('badBody')]
    public function testInvalidFieldsAndTypesDoNotMutate(string $field, mixed $value, int $status): void
    {
        $initial = $this->create();
        $command = $this->updateBody();
        $command[$field] = $value;
        $this->request('PUT', '/api/v1/debts/'.$initial['id'], 0, $command, etag: '"1"');
        $this->failure($status, 400 === $status ? 'INVALID_REQUEST' : 'VALIDATION_ERROR');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT version FROM debt WHERE id=?', [$initial['id']]));
    }

    /** @return iterable<array{string,mixed,int}> */
    public static function badBody(): iterable
    {
        foreach ([0, -1, 2147483648, 1.5, '100', true, null] as $amount) {
            yield ['totalAmount', $amount, 422];
        }
        yield ['payerId', 'immutable', 400];
        yield ['version', 1, 400];
        yield ['title', '  ', 422];
        yield ['participantIds', [], 422];
        yield ['participantIds', [7], 422];
        yield ['includePayerInSplit', 'true', 422];
    }

    public function testCurrentInactiveRemainsCountedAndInactiveRestorationFails(): void
    {
        $initial = $this->create();
        $path = '/api/v1/debts/'.$initial['id'];
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[2]]);
        $body = $this->command();
        unset($body['payerId']);
        $body['totalAmount'] = 1201;
        $this->request('PUT', $path, 0, $body, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(3, $this->body()['participantCount']);
        self::assertSame(401, $this->body()['shareAmount']);
        $removed = [...$body, 'participantIds' => [$this->users[1]]];
        $this->request('PUT', $path, 0, $removed, etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        $this->request('PUT', $path, 0, $body, etag: '"3"');
        $this->failure(409, 'INACTIVE_USER');
        $this->request('PUT', $path, null, $body, etag: '"3"');
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
    }

    public function testDeleteSoftRemovesDebtAndSharesButPreservesCompositionManualHistoryAndDirectRead(): void
    {
        $initial = $this->create();
        $path = '/api/v1/debts/'.$initial['id'];
        $share = array_values(array_filter($initial['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[1]))[0];
        $connectId = (string) $this->db->fetchOne('SELECT connect_id FROM transfer WHERE id=?', [$share['transferId']]);
        $manualId = Uuid::v4()->toRfc4122();
        $this->db->insert('transfer', ['id' => $manualId, 'connect_id' => $connectId, 'sender_id' => $this->users[1], 'receiver_id' => $this->users[0], 'amount' => 100, 'type' => 'MANUAL', 'created_by_id' => $this->users[1], 'created_at' => '2026-10-02 00:00:00+00', 'is_deleted' => false, 'version' => 1], ['is_deleted' => 'boolean']);
        $participantRows = $this->db->fetchAllAssociative('SELECT id,user_id,is_deleted FROM debt_participant WHERE debt_id=? ORDER BY id', [$initial['id']]);

        $this->request('DELETE', $path, 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame(['is_deleted' => true, 'version' => 2], $this->db->fetchAssociative('SELECT is_deleted,version FROM debt WHERE id=?', [$initial['id']]));
        self::assertEquals($participantRows, $this->db->fetchAllAssociative('SELECT id,user_id,is_deleted FROM debt_participant WHERE debt_id=? ORDER BY id', [$initial['id']]));
        self::assertSame(0, (int) $this->db->fetchOne('SELECT count(*) FROM transfer WHERE debt_id=? AND is_deleted=false', [$initial['id']]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM transfer WHERE debt_id=? AND is_deleted=true AND version=2', [$initial['id']]));
        self::assertSame(['is_deleted' => false, 'version' => 1], $this->db->fetchAssociative('SELECT is_deleted,version FROM transfer WHERE id=?', [$manualId]));

        foreach ([0, 1, 2] as $viewer) {
            $this->request('GET', $path, $viewer);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('ETag', '"2"');
            self::assertTrue($this->body()['isDeleted']);
            self::assertFalse($this->body()['canEdit']);
            self::assertFalse($this->body()['canDelete']);
            self::assertCount(3, $this->body()['participants']);
            $this->request('GET', '/api/v1/debts', $viewer);
            self::assertSame($initial['id'], $this->body()['items'][0]['id']);
            self::assertTrue($this->body()['items'][0]['isDeleted']);
            self::assertFalse($this->body()['items'][0]['canEdit']);
            $this->request('GET', '/api/v1/debts?status=active', $viewer);
            self::assertSame([], $this->body()['items']);
        }
        $this->request('GET', '/api/v1/transfers/'.$share['transferId'], 1);
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->body()['isDeleted']);
        self::assertTrue($this->body()['debtReference']['isAccessible']);
        self::assertTrue($this->body()['debtReference']['isDeleted']);
        $this->request('GET', '/api/v1/transfers/'.$manualId, 1);
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->body()['isDeleted']);
        $this->request('GET', '/api/v1/connects/'.$connectId, 1);
        self::assertSame(100, $this->body()['balanceAmount']);
    }

    public function testDeletedListUsesFrozenAccessAndPaginatesAfterFiltering(): void
    {
        $first = $this->create();
        $path = '/api/v1/debts/'.$first['id'];
        $this->request('PUT', $path, 0, $this->updateBody(), etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        $this->request('DELETE', $path, 0, etag: '"2"');
        self::assertResponseStatusCodeSame(204);
        $this->create();
        $this->request('GET', '/api/v1/debts?limit=1', 1);
        $page = $this->body();
        self::assertTrue($page['pagination']['hasMore']);
        $this->request('GET', '/api/v1/debts?limit=1&cursor='.$page['pagination']['nextCursor'], 1);
        self::assertCount(1, $this->body()['items']);
        self::assertNotSame($page['items'][0]['id'], $this->body()['items'][0]['id']);
        $this->request('GET', '/api/v1/debts', 2);
        self::assertNotContains($first['id'], array_column($this->body()['items'], 'id'));
        $this->request('GET', $path, 2);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debts', 3);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/debts?status=deleted', 0);
        $this->failure(400, 'INVALID_REQUEST');
    }

    public function testDeleteEnforcesAclFreezeDeletedVersionAndAuthenticationWithoutMutation(): void
    {
        $initial = $this->create();
        $path = '/api/v1/debts/'.$initial['id'];
        $this->request('DELETE', $path, 1, etag: '"1"');
        $this->failure(403, 'FORBIDDEN');
        $this->request('DELETE', $path, 3, etag: '"1"');
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('DELETE', $path, 0, etag: '"2"');
        $this->failure(409, 'VERSION_CONFLICT');
        self::assertSame(['expectedVersion' => 2, 'actualVersion' => 1], $this->body()['error']['details']);
        $this->request('DELETE', $path, null, etag: '"1"');
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
        $otherPayer = $this->command();
        $otherPayer['payerId'] = $this->users[1];
        $otherPayer['participantIds'] = [$this->users[0], $this->users[2]];
        $this->request('POST', '/api/v1/debts', 0, $otherPayer, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $frozenPath = '/api/v1/debts/'.$this->body()['id'];
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[1]]);
        $this->request('DELETE', $frozenPath, 0, etag: '"1"');
        $this->failure(409, 'DEBT_FROZEN');
        $this->db->executeStatement('UPDATE app_user SET is_active=true WHERE id=?', [$this->users[1]]);
        $this->request('DELETE', $path, 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        $this->request('DELETE', $path, 0, etag: '"2"');
        $this->failure(409, 'DEBT_DELETED');
        self::assertSame(2, (int) $this->db->fetchOne('SELECT version FROM debt WHERE id=?', [$initial['id']]));
    }

    #[DataProvider('badHeaders')]
    public function testDeleteRequiresStrictIfMatch(?string $etag, int $status, string $code): void
    {
        $initial = $this->create();
        $this->request('DELETE', '/api/v1/debts/'.$initial['id'], 0, etag: $etag);
        $this->failure($status, $code);
        self::assertFalse((bool) $this->db->fetchOne('SELECT is_deleted FROM debt WHERE id=?', [$initial['id']]));
    }
}
