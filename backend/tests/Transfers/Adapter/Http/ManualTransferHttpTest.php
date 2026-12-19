<?php

declare(strict_types=1);

namespace App\Tests\Transfers\Adapter\Http;

use App\IdentityAccess\Application\Port\AccessTokenIssuerPort;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class ManualTransferHttpTest extends WebTestCase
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

    private function connect(int $other = 1): string
    {
        $pair = [$this->users[0], $this->users[$other]];
        sort($pair);

        return (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id=? AND second_user_id=?', $pair);
    }

    /** @return array<string,mixed> */
    private function command(): array
    {
        return ['senderId' => $this->users[1], 'receiverId' => $this->users[0], 'amount' => 700];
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

    /** @param array<string, mixed> $payload */
    private function assertNoForeignEmails(array $payload, int $viewer): void
    {
        $response = json_encode($payload, JSON_THROW_ON_ERROR);
        foreach ($this->users as $index => $id) {
            if ($index !== $viewer) {
                self::assertStringNotContainsString($id.'@example.test', $response);
            }
        }
    }

    /** @return array<string,mixed> */
    private function createManual(): array
    {
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 0, $this->command(), Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);

        return $this->body();
    }

    public function testManualCurrencyAndRateRemainAttachedToOriginalPayment(): void
    {
        $body = $this->command() + ['currency' => 'USD', 'manualRate' => '0.9'];
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 0, $body, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/transfers/'.$this->body()['id'];
        $this->request('GET', $path);
        self::assertSame('USD', $this->body()['currency']);
        self::assertSame('EUR', $this->body()['rateCurrency']);
        $this->request('PUT', $path, 0, array_replace($body, ['manualRate' => '0.95']), etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('0.95', $this->body()['manualRate']);
        $this->request('PUT', $path, 0, array_replace($body, ['currency' => 'RSD']), etag: '"2"');
        $this->failure(422, 'VALIDATION_ERROR');
    }

    public function testBothDirectionsAuthorsReplayAndOverpayment(): void
    {
        $connect = $this->connect();
        $path = '/api/v1/connects/'.$connect.'/transfers';
        $key = Uuid::v4()->toRfc4122();
        $this->request('POST', $path, 0, $this->command(), $key);
        self::assertResponseStatusCodeSame(201);
        $first = $this->body();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertResponseHeaderSame('Location', '/api/v1/transfers/'.$first['id']);
        self::assertResponseHeaderSame('ETag', '"1"');
        self::assertSame($this->users[0], $first['createdBy']['id']);
        self::assertNull($first['debtReference']);
        self::assertNull($first['relatedTransferId']);
        $this->request('POST', $path, 0, $this->command(), $key);
        self::assertResponseStatusCodeSame(201);
        self::assertEquals($first, $this->body());
        self::assertResponseHeaderSame('Location', '/api/v1/transfers/'.$first['id']);
        self::assertResponseHeaderSame('ETag', '"1"');
        $changedPair = $this->command();
        $changedPair['senderId'] = $this->users[3];
        $this->request('POST', $path, 0, $changedPair, $key);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');
        $command = $this->command();
        $command['amount'] = 1001;
        $this->request('POST', $path, 0, $command, $key);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');
        $command['senderId'] = $this->users[0];
        $command['receiverId'] = $this->users[1];
        $this->request('POST', $path, 1, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        self::assertSame($this->users[1], $this->body()['createdBy']['id']);
        foreach ([0 => 301, 1 => -301] as $viewer => $amount) {
            $this->request('GET', '/api/v1/connects/'.$connect, $viewer);
            $connectView = $this->body();
            self::assertSame($amount, $connectView['balanceAmount']);
            $this->assertNoForeignEmails($connectView, $viewer);
            $this->request('GET', $path, $viewer);
            $history = $this->body();
            self::assertCount(2, $history['items']);
            $this->assertNoForeignEmails($history, $viewer);
            $this->request('GET', '/api/v1/transfers/'.$first['id'], $viewer);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('ETag', '"1"');
            $transfer = $this->body();
            self::assertSame('MANUAL', $transfer['type']);
            $this->assertNoForeignEmails($transfer, $viewer);
        }
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt WHERE created_by_id IN (?,?)', [$this->users[0], $this->users[1]]));
        self::assertStringNotContainsString('@example.test', json_encode($first, JSON_THROW_ON_ERROR));
    }

    public function testHiddenConnectActiveSidesAndKeyRequirements(): void
    {
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        $hiddenConnectError = null;
        foreach ([$path, '/api/v1/connects/'.Uuid::v4()->toRfc4122().'/transfers', '/api/v1/connects/invalid/transfers'] as $route) {
            $this->request('POST', $route, 3, $this->command(), Uuid::v4()->toRfc4122());
            $this->failure(404, 'RESOURCE_NOT_FOUND');
            $error = $this->body()['error'];
            if (null !== $hiddenConnectError) {
                self::assertSame($hiddenConnectError['code'], $error['code']);
                self::assertSame($hiddenConnectError['message'], $error['message']);
            }
            $hiddenConnectError = $error;
            foreach (['Financial person', 'senderId', 'password', 'SQL', 'trace', '@example.test'] as $secret) {
                self::assertStringNotContainsString($secret, (string) $this->client->getResponse()->getContent());
            }
        }
        $this->request('POST', $path, null, $this->command(), Uuid::v4()->toRfc4122());
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
        $this->request('POST', $path, 0, $this->command());
        $this->failure(400, 'IDEMPOTENCY_KEY_REQUIRED');
        $this->request('POST', $path, 0, $this->command(), 'invalid');
        $this->failure(400, 'INVALID_REQUEST');
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[1]]);
        $this->request('POST', $path, 0, $this->command(), Uuid::v4()->toRfc4122());
        $this->failure(409, 'INACTIVE_USER');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer WHERE connect_id=?', [$this->connect()]));
    }

    #[DataProvider('invalidWire')]
    public function testRejectsInvalidWireWithoutEffects(string $field, mixed $value, int $status): void
    {
        $body = $this->command();
        $body[$field] = $value;
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 0, $body, Uuid::v4()->toRfc4122());
        $this->failure($status, 400 === $status ? 'INVALID_REQUEST' : 'VALIDATION_ERROR');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer WHERE connect_id=?', [$this->connect()]));
    }

    /** @return iterable<string,array{string,mixed,int}> */
    public static function invalidWire(): iterable
    {
        foreach ([0, -1, 2147483648, 1.5, '100', true, null, [], (object) []] as $n => $value) {
            yield 'amount '.$n => ['amount', $value, 422];
        }
        yield 'sender uuid' => ['senderId', 'invalid', 422];
        yield 'receiver type' => ['receiverId', [], 422];
        yield 'extra field' => ['createdById', 'ignored', 400];
        yield 'invalid relation uuid' => ['relatedTransferId', 'not-a-uuid', 422];
    }

    public function testWrongPairSelfTransferMissingFieldAndCrossTargetKey(): void
    {
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        foreach ([$this->users[0], $this->users[2], $this->users[3]] as $sender) {
            $body = $this->command();
            $body['senderId'] = $sender;
            $this->request('POST', $path, 0, $body, Uuid::v4()->toRfc4122());
            $this->failure(422, 'VALIDATION_ERROR');
        }
        $body = $this->command();
        unset($body['amount']);
        $this->request('POST', $path, 0, $body, Uuid::v4()->toRfc4122());
        $this->failure(422, 'VALIDATION_ERROR');
        $key = Uuid::v4()->toRfc4122();
        $this->request('POST', $path, 0, $this->command(), $key);
        self::assertResponseStatusCodeSame(201);
        $body = $this->command();
        $body['senderId'] = $this->users[2];
        $this->request('POST', '/api/v1/connects/'.$this->connect(2).'/transfers', 0, $body, $key);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');
    }

    public function testUpdateSupportsAmountDirectionNoOpAndVersionCheckedBalance(): void
    {
        $manual = $this->createManual();
        $path = '/api/v1/transfers/'.$manual['id'];
        $update = ['senderId' => $this->users[0], 'receiverId' => $this->users[1], 'amount' => 900];
        $this->request('PUT', $path, 0, $update, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"2"');
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSame(2, $this->body()['version']);
        self::assertSame(900, $this->body()['amount']);
        self::assertSame($this->users[0], $this->body()['sender']['id']);
        self::assertSame($this->users[1], $this->body()['receiver']['id']);
        $this->request('GET', '/api/v1/connects/'.$this->connect(), 0);
        self::assertSame(900, $this->body()['balanceAmount']);
        $this->request('PUT', $path, 0, $update, etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"2"');
        $this->request('PUT', $path, 0, ['senderId' => $this->users[1], 'receiverId' => $this->users[0], 'amount' => 800], etag: '"1"');
        $this->failure(409, 'VERSION_CONFLICT');
        self::assertSame(['expectedVersion' => 1, 'actualVersion' => 2], $this->body()['error']['details']);
        self::assertSame(2, (int) $this->db->fetchOne('SELECT version FROM transfer WHERE id=?', [$manual['id']]));
    }

    public function testDeleteSoftRemovesManualFromBalanceAndPreservesBothHistoryViews(): void
    {
        $manual = $this->createManual();
        $path = '/api/v1/transfers/'.$manual['id'];
        $this->request('DELETE', $path, 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $this->client->getResponse()->getContent());
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        foreach ([0, 1] as $viewer) {
            $this->request('GET', $path, $viewer);
            self::assertResponseStatusCodeSame(200);
            self::assertResponseHeaderSame('ETag', '"2"');
            self::assertTrue($this->body()['isDeleted']);
            self::assertFalse($this->body()['canEdit']);
            self::assertFalse($this->body()['canDelete']);
            $this->request('GET', '/api/v1/connects/'.$this->connect(), $viewer);
            self::assertSame(0, $this->body()['balanceAmount']);
            $this->request('GET', '/api/v1/connects/'.$this->connect().'/transfers', $viewer);
            self::assertCount(1, $this->body()['items']);
            self::assertTrue($this->body()['items'][0]['isDeleted']);
        }
        $this->request('DELETE', $path, 0, etag: '"2"');
        $this->failure(409, 'TRANSFER_DELETED');
    }

    public function testWritersEnforceAclActiveSidesOriginalPairAndAutomaticImmutability(): void
    {
        $manual = $this->createManual();
        $path = '/api/v1/transfers/'.$manual['id'];
        $update = ['senderId' => $this->users[0], 'receiverId' => $this->users[1], 'amount' => 900];
        $this->request('PUT', $path, 1, $update, etag: '"1"');
        $this->failure(403, 'FORBIDDEN');
        $this->request('DELETE', $path, 3, etag: '"1"');
        $this->failure(404, 'TRANSFER_NOT_AVAILABLE');
        $wrongPair = ['senderId' => $this->users[0], 'receiverId' => $this->users[2], 'amount' => 900];
        $this->request('PUT', $path, 0, $wrongPair, etag: '"1"');
        $this->failure(422, 'VALIDATION_ERROR');
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[1]]);
        $this->request('PUT', $path, 0, $update, etag: '"1"');
        $this->failure(409, 'TRANSFER_FROZEN');
        $this->db->executeStatement('UPDATE app_user SET is_active=true WHERE id=?', [$this->users[1]]);

        $debt = ['title' => 'Automatic', 'description' => null, 'totalAmount' => 100, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => false];
        $this->request('POST', '/api/v1/debts', 0, $debt, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $shareId = $this->body()['participants'][0]['transferId'];
        self::assertIsString($shareId);
        foreach (['PUT', 'DELETE'] as $method) {
            $this->request($method, '/api/v1/transfers/'.$shareId, 0, 'PUT' === $method ? $update : null, etag: '"1"');
            $this->failure(403, 'AUTOMATIC_TRANSFER_IMMUTABLE');
        }
        self::assertFalse((bool) $this->db->fetchOne('SELECT is_deleted FROM transfer WHERE id=?', [$manual['id']]));
    }

    private function markRatesUnavailable(): void
    {
        $this->db->executeStatement("UPDATE currency_market SET cache_policy = jsonb_set(cache_policy, '{rates}', ?::jsonb)", [
            json_encode(['expiresAt' => 0, 'retryAt' => time() + 30], JSON_THROW_ON_ERROR),
        ]);
    }

    public function testMissingQuoteFailsSummaryAndRollsBackLinkedPayment(): void
    {
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $expense = ['title' => 'Offline currency', 'totalAmount' => 2000, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => false];
        $this->request('POST', '/api/v1/debts', 0, $expense, $key());
        self::assertResponseStatusCodeSame(201);
        $this->request('POST', '/api/v1/debts', 0, $expense + ['currency' => 'CAD'], $key());
        self::assertResponseStatusCodeSame(201);
        $share = $this->body()['participants'][0]['transferId'];
        $this->markRatesUnavailable();
        $this->request('GET', '/api/v1/transfers/balance-summary', 1);
        $this->failure(503, 'EXCHANGE_RATE_UNAVAILABLE');
        self::assertArrayNotHasKey('totalOwedAmount', $this->body());
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 1, $this->command() + ['relatedTransferId' => $share], $key());
        $this->failure(503, 'EXCHANGE_RATE_UNAVAILABLE');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer WHERE related_transfer_id=?', [$share]));
    }

    public function testViewerBalanceFollowsOnlyOpenExposureAndUsesPairSpecificRates(): void
    {
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $expense = ['title' => 'Dinar meal', 'totalAmount' => 240000, 'currency' => 'RSD', 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => true];
        $this->request('POST', '/api/v1/debts', 0, $expense, $key());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $share = $debt['participants'][0]['transferId'] ?? $debt['participants'][1]['transferId'];
        $balance = '/api/v1/connects/'.$this->connect();
        $this->request('GET', $balance, 1);
        self::assertSame(-960, $this->body()['balanceAmount']);
        $this->db->executeStatement("UPDATE currency_market SET rates = jsonb_set(rates, '{RSD,value}', to_jsonb('120'::text))");
        $this->markRatesUnavailable();
        $this->request('GET', $balance, 1);
        self::assertSame(-1000, $this->body()['balanceAmount']);
        $this->request('POST', $balance.'/transfers', 1, [...$this->command(), 'amount' => 1040, 'relatedTransferId' => $share], $key());
        self::assertResponseStatusCodeSame(201);
        $this->db->update('app_user', ['currency' => 'RSD'], ['id' => $this->users[0]]);
        $this->request('GET', $balance, 0);
        self::assertSame(-4800, $this->body()['balanceAmount']);
        $this->request('GET', $balance, 1);
        self::assertSame(40, $this->body()['balanceAmount']);
    }

    public function testPartialCrossCurrencyPaymentsAndCorrections(): void
    {
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $this->request('POST', '/api/v1/debts', 0, ['title' => 'RSD dinner', 'totalAmount' => 240000, 'currency' => 'RSD', 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => true], $key());
        self::assertResponseStatusCodeSame(201);
        $share = $this->body()['participants'][0]['transferId'] ?? $this->body()['participants'][1]['transferId'];
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        $payment = [...$this->command(), 'relatedTransferId' => $share, 'currency' => 'EUR', 'amount' => 480];
        $this->request('POST', $path, 1, $payment, $key());
        self::assertResponseStatusCodeSame(201);
        $first = '/api/v1/transfers/'.$this->body()['id'];
        self::assertSame(60000, $this->body()['creditedAmount']);
        $this->request('POST', $path, 0, [...$payment, 'currency' => 'RSD', 'amount' => 60000], $key());
        self::assertResponseStatusCodeSame(201);
        $second = '/api/v1/transfers/'.$this->body()['id'];
        $this->request('GET', '/api/v1/transfers/'.$share);
        self::assertSame(0, $this->body()['remainingAmount']);
        $this->request('DELETE', $second, 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        $this->request('PUT', $first, 1, [...$payment, 'amount' => 1000], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(40, $this->body()['excessAmount']);
        $this->request('PUT', $first, 1, [...$payment, 'amount' => 1000, 'manualRate' => '120'], etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(0, $this->body()['excessAmount']);
        $this->request('PUT', $first, 1, [...$payment, 'amount' => 800], etag: '"3"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(96000, $this->body()['creditedAmount']);
        $this->request('GET', '/api/v1/transfers/'.$share);
        self::assertSame(24000, $this->body()['remainingAmount']);
        $this->request('POST', $path, 0, [...$payment, 'senderId' => $this->users[0], 'receiverId' => $this->users[1]], $key());
        $this->failure(422, 'VALIDATION_ERROR');
    }

    /** @return array<string,mixed> */
    private function sharedDinner(string $currency = 'EUR'): array
    {
        [$a, $v, $b] = $this->users;
        $expense = [
            'title' => 'Shared dinner',
            'totalAmount' => 12000,
            'currency' => $currency,
            'participantIds' => [$a, $v, $b],
            'payers' => [['userId' => $a, 'amount' => 7000], ['userId' => $b, 'amount' => 5000]],
        ];
        $this->request('POST', '/api/v1/debts', 0, $expense, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);

        return $this->body();
    }

    public function testMixedPaymentLinksReplayInOrderAndRestoreRemainingOnClearAndDelete(): void
    {
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $expense = $this->sharedDinner('RSD');
        $part = array_column($expense['obligations'], null, 'creditorId')[$this->users[0]];
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        $base = [...$this->command(), 'currency' => 'EUR', 'amount' => 20];
        $first = [...$base, 'relatedDebtId' => strtoupper($expense['id']), 'manualRate' => '100'];
        $retry = $key();
        $this->request('POST', $path, 1, $first, $retry);
        self::assertResponseStatusCodeSame(201);
        $payment = $this->body();
        $edit = '/api/v1/transfers/'.$payment['id'];
        self::assertSame(3000, $payment['availableBeforePayment']);
        self::assertSame(1000, $payment['shareRemainingAmount']);
        self::assertSame(2000, $payment['creditedAmount']);
        self::assertSame('RSD', $payment['shareCurrency']);
        self::assertSame('100', $payment['settlementRate']);
        self::assertNull($payment['relatedTransferId']);
        self::assertSame($expense['id'], $payment['relatedDebtId']);
        $this->request('POST', $path, 1, [...$first, 'relatedDebtId' => $expense['id']], $retry);
        self::assertSame($payment['id'], $this->body()['id']);
        $this->request('POST', $path, 1, $base, $retry);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');

        $this->request('POST', $path, 0, [...$base, 'relatedTransferId' => $part['transferId'], 'manualRate' => '100'], $key());
        self::assertResponseStatusCodeSame(201);
        $second = '/api/v1/transfers/'.$this->body()['id'];
        self::assertSame(1000, $this->body()['availableBeforePayment']);
        self::assertSame(1000, $this->body()['creditedAmount']);
        self::assertSame(10, $this->body()['excessAmount']);

        $this->request('PUT', $edit, 1, [...$base, 'amount' => 8], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame('100', $this->body()['settlementRate']);
        self::assertSame(800, $this->body()['creditedAmount']);
        self::assertSame(200, $this->body()['shareRemainingAmount']);
        $this->request('GET', $second);
        self::assertSame(2200, $this->body()['availableBeforePayment']);
        self::assertSame(2000, $this->body()['creditedAmount']);
        self::assertSame(0, $this->body()['excessAmount']);

        $this->request('PUT', $edit, 1, [...$base, 'manualRate' => '125'], etag: '"2"');
        self::assertSame(2500, $this->body()['creditedAmount']);
        $this->request('GET', $second);
        self::assertSame(500, $this->body()['creditedAmount']);
        self::assertSame(15, $this->body()['excessAmount']);
        $this->request('PUT', $edit, 1, [...$base, 'relatedDebtId' => null, 'manualRate' => null], etag: '"3"');
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->body()['settlementRate']);
        $this->request('GET', $second);
        self::assertSame(3000, $this->body()['availableBeforePayment']);
        self::assertSame(1000, $this->body()['shareRemainingAmount']);

        $this->request('PUT', $edit, 1, $first, etag: '"4"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(1000, $this->body()['creditedAmount']);
        self::assertSame(10, $this->body()['excessAmount']);
        $this->request('DELETE', $second, 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        $this->request('GET', $edit, 1);
        self::assertSame(2000, $this->body()['creditedAmount']);
        self::assertSame(0, $this->body()['excessAmount']);
        $this->request('DELETE', '/api/v1/debts/'.$expense['id'], 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        $this->request('GET', $edit, 1);
        self::assertSame(0, $this->body()['creditedAmount']);
        self::assertNull($this->body()['availableBeforePayment']);
        $this->request('GET', '/api/v1/connects/'.$this->connect(), 1);
        self::assertSame(20, $this->body()['balanceAmount']);
    }

    public function testPaymentThresholdAccountsForDifferentCurrencyPrecisions(): void
    {
        $expense = $this->sharedDinner('JPY');
        $base = [...$this->command(), 'currency' => 'KWD', 'manualRate' => '400', 'relatedDebtId' => $expense['id']];
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 1, [...$base, 'amount' => 7501], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        self::assertSame(3000, $this->body()['creditedAmount']);
        self::assertSame(1, $this->body()['excessAmount']);
        $this->request('PUT', '/api/v1/transfers/'.$this->body()['id'], 1, [...$base, 'amount' => 7499], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(2999, $this->body()['creditedAmount']);
        self::assertSame(0, $this->body()['excessAmount']);
        self::assertSame(1, $this->body()['shareRemainingAmount']);
    }

    public function testReassigningPaymentReplaysBothExpensesAndRejectsInvalidTargetsAtomically(): void
    {
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $first = $this->sharedDinner();
        $second = $this->sharedDinner();
        $part = array_column($first['obligations'], null, 'creditorId')[$this->users[0]];
        $base = [...$this->command(), 'amount' => 3500];
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        foreach ([
            ['relatedDebtId' => $key()],
            ['relatedDebtId' => $first['id'], 'relatedTransferId' => $part['transferId']],
            ['relatedDebtId' => $first['id'], 'receiverId' => $this->users[1], 'senderId' => $this->users[0]],
        ] as $invalid) {
            $this->request('POST', $path, 1, [...$base, ...$invalid], $key());
            $this->failure(422, 'VALIDATION_ERROR');
        }
        $this->request('POST', $path, 3, [...$base, 'relatedDebtId' => $first['id']], $key());
        $this->failure(404, 'RESOURCE_NOT_FOUND');
        $this->request('POST', $path, 0, [...$base, 'relatedDebtId' => $first['id']], $key());
        self::assertResponseStatusCodeSame(201);
        $edit = '/api/v1/transfers/'.$this->body()['id'];
        self::assertSame(500, $this->body()['excessAmount']);
        $this->request('PUT', $edit, 0, [...$base, 'relatedDebtId' => $second['id']], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(3000, $this->body()['creditedAmount']);
        self::assertSame($second['id'], $this->body()['debtReference']['id']);
        $this->request('GET', '/api/v1/transfers/'.$part['transferId']);
        self::assertSame(3000, $this->body()['remainingAmount']);
        $this->request('PUT', $edit, 0, [...$base, 'relatedDebtId' => $key()], etag: '"2"');
        $this->failure(422, 'VALIDATION_ERROR');
        $this->request('GET', $edit);
        self::assertSame(2, $this->body()['version']);
        self::assertSame($second['id'], $this->body()['relatedDebtId']);
        $this->request('PUT', $edit, 0, [...$base, 'relatedTransferId' => $part['transferId']], etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($part['transferId'], $this->body()['relatedTransferId']);
        self::assertNull($this->body()['relatedDebtId'] ?? null);
        $this->request('GET', '/api/v1/transfers/'.$part['transferId']);
        self::assertSame(0, $this->body()['remainingAmount']);
        $this->request('GET', '/api/v1/debts/'.$second['id']);
        self::assertSame(4000, array_sum(array_column($this->body()['obligations'], 'remainingAmount')));
    }

    public function testFormerPayeeKeepsOnlyThePaymentAfterAReplacement(): void
    {
        [$a, $v, $b] = $this->users;
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $expense = ['title' => 'Private tickets', 'participantIds' => [$v], 'payers' => [['userId' => $a, 'amount' => 6000], ['userId' => $b, 'amount' => 3000]], 'totalAmount' => 9000];
        $this->request('POST', '/api/v1/debts', 0, $expense, $key());
        self::assertResponseStatusCodeSame(201);
        $id = $this->body()['id'];
        $this->request('GET', '/api/v1/debts/'.$id, 1);
        $path = '/api/v1/connects/'.$this->body()['payers'][1]['connectId'];
        $body = ['senderId' => $v, 'receiverId' => $b, 'amount' => 3000, 'relatedDebtId' => $id];
        $this->request('POST', $path.'/transfers', 2, $body, $key());
        self::assertResponseStatusCodeSame(201);
        $payment = '/api/v1/transfers/'.$this->body()['id'];
        $expense['payers'] = [['userId' => $a, 'amount' => 9000]];
        $this->request('PUT', '/api/v1/debts/'.$id, 0, $expense, etag: '"1"');
        self::assertResponseIsSuccessful();
        $this->request('GET', $payment, 2);
        self::assertSame(['id' => $id, 'isAccessible' => false], $this->body()['debtReference']);
        self::assertSame(0, $this->body()['creditedAmount']);
        self::assertSame(3000, $this->body()['excessAmount']);
        $this->request('GET', $path, 2);
        self::assertSame(-3000, $this->body()['balanceAmount']);
        $this->request('POST', $path.'/transfers', 2, $body, $key());
        $this->failure(422, 'VALIDATION_ERROR');
        $this->request('PUT', $payment, 2, [...$body, 'amount' => 3500], etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame(3500, $this->body()['excessAmount']);
        $this->request('GET', '/api/v1/debts/'.$id, 2);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
    }

    public function testRelatedShareSupportsHistoricalRetentionAndClear(): void
    {
        $debtBody = ['title' => 'Shared dinner', 'description' => null, 'totalAmount' => 1000, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => false];
        $this->request('POST', '/api/v1/debts', 0, $debtBody, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $shareId = $debt['participants'][0]['transferId'];
        $this->request('POST', '/api/v1/debts', 0, [...$debtBody, 'participantIds' => [$this->users[2]]], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $foreignShare = $this->body()['participants'][0]['transferId'];
        $path = '/api/v1/connects/'.$this->connect().'/transfers';
        $this->request('POST', $path, 0, [...$this->command(), 'relatedTransferId' => $foreignShare], Uuid::v4()->toRfc4122());
        $this->failure(422, 'VALIDATION_ERROR');
        $key = Uuid::v4()->toRfc4122();
        $command = [...$this->command(), 'relatedTransferId' => $shareId, 'amount' => 5000];
        $this->request('POST', $path, 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $manual = $this->body();
        self::assertSame($shareId, $manual['relatedTransferId']);
        $this->request('POST', $path, 0, $command, $key);
        self::assertSame($manual['id'], $this->body()['id']);
        $this->request('POST', $path, 0, [...$command, 'relatedTransferId' => null], $key);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');
        $this->request('DELETE', '/api/v1/debts/'.$debt['id'], 0, etag: '"1"');
        self::assertResponseStatusCodeSame(204);
        $manualPath = '/api/v1/transfers/'.$manual['id'];
        $update = [...$this->command(), 'amount' => 6000];
        $this->request('PUT', $manualPath, 0, $update, etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($shareId, $this->body()['relatedTransferId']);
        $this->request('GET', '/api/v1/connects/'.$this->connect(), 0);
        self::assertSame(-6000, $this->body()['balanceAmount']);
        $this->request('PUT', $manualPath, 0, [...$update, 'relatedTransferId' => null], etag: '"2"');
        self::assertResponseStatusCodeSame(200);
        self::assertNull($this->body()['relatedTransferId']);
        $this->request('PUT', $manualPath, 0, [...$update, 'relatedTransferId' => $shareId], etag: '"3"');
        $this->failure(422, 'VALIDATION_ERROR');
        $this->request('POST', $path, 0, [...$command, 'relatedTransferId' => Uuid::v4()->toRfc4122()], Uuid::v4()->toRfc4122());
        $this->failure(422, 'VALIDATION_ERROR');
        $this->request('POST', $path, 0, [...$command, 'relatedTransferId' => $manual['id']], Uuid::v4()->toRfc4122());
        $this->failure(422, 'VALIDATION_ERROR');
    }

    public function testRelatedShareDoesNotRevealDebtToExcludedParticipant(): void
    {
        $debtBody = ['title' => 'Private expense title', 'description' => null, 'totalAmount' => 1000, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1], $this->users[2]], 'includePayerInSplit' => false];
        $this->request('POST', '/api/v1/debts', 0, $debtBody, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $share = array_values(array_filter($debt['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[1]))[0]['transferId'];
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 0, [...$this->command(), 'relatedTransferId' => $share], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $manualId = $this->body()['id'];
        self::assertSame(500, $this->body()['creditedAmount']);
        self::assertSame(200, $this->body()['excessAmount']);
        $this->request('PUT', '/api/v1/debts/'.$debt['id'], 0, ['title' => $debtBody['title'], 'description' => null, 'totalAmount' => 1000, 'participantIds' => [$this->users[2]], 'includePayerInSplit' => false], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        $this->request('GET', '/api/v1/transfers/'.$manualId, 1);
        self::assertSame($share, $this->body()['relatedTransferId']);
        self::assertSame(0, $this->body()['creditedAmount']);
        self::assertNull($this->body()['excessAmount']);
        self::assertStringNotContainsString('Private expense title', json_encode($this->body(), JSON_THROW_ON_ERROR));
        $this->request('GET', '/api/v1/transfers/'.$share, 1);
        self::assertSame(['id' => $debt['id'], 'isAccessible' => false], $this->body()['debtReference']);
        $this->request('GET', '/api/v1/connects/'.$this->connect(), 1);
        self::assertSame(700, $this->body()['balanceAmount']);

        unset($debtBody['payerId']);
        $this->request('PUT', '/api/v1/debts/'.$debt['id'], 0, $debtBody, etag: '"2"');
        self::assertResponseIsSuccessful();
        $this->request('GET', '/api/v1/transfers/'.$manualId, 1);
        self::assertSame($share, $this->body()['relatedTransferId']);
        self::assertSame(500, $this->body()['creditedAmount']);
        self::assertSame(200, $this->body()['excessAmount']);
    }

    public function testChangingRelatedShareIsVersionedAndInvalidReplacementDoesNotChangeTransfer(): void
    {
        $debt = ['title' => 'Dinner', 'description' => null, 'totalAmount' => 1000, 'payerId' => $this->users[0], 'participantIds' => [$this->users[1]], 'includePayerInSplit' => false];
        $shares = [];
        foreach (['Dinner', 'Lunch'] as $title) {
            $this->request('POST', '/api/v1/debts', 0, [...$debt, 'title' => $title], Uuid::v4()->toRfc4122());
            self::assertResponseStatusCodeSame(201);
            $shares[] = $this->body()['participants'][0]['transferId'];
        }
        $this->request('POST', '/api/v1/connects/'.$this->connect().'/transfers', 0, [...$this->command(), 'relatedTransferId' => $shares[0]], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/transfers/'.$this->body()['id'];
        $this->request('PUT', $path, 0, [...$this->command(), 'relatedTransferId' => $shares[1]], etag: '"1"');
        self::assertResponseStatusCodeSame(200);
        self::assertSame($shares[1], $this->body()['relatedTransferId']);
        self::assertSame(2, $this->body()['version']);
        $this->request('PUT', $path, 0, [...$this->command(), 'relatedTransferId' => Uuid::v4()->toRfc4122(), 'amount' => 9999], etag: '"2"');
        $this->failure(422, 'VALIDATION_ERROR');
        $this->request('GET', $path, 0);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($shares[1], $this->body()['relatedTransferId']);
        self::assertSame($this->command()['amount'], $this->body()['amount']);
        self::assertSame(2, $this->body()['version']);
    }

    public function testWritersRequireStrictIfMatchAndRejectUnknownFields(): void
    {
        $manual = $this->createManual();
        $path = '/api/v1/transfers/'.$manual['id'];
        $update = ['senderId' => $this->users[0], 'receiverId' => $this->users[1], 'amount' => 900];
        foreach ([null, ''] as $etag) {
            $this->request('PUT', $path, 0, $update, etag: $etag);
            $this->failure(428, 'PRECONDITION_REQUIRED');
        }
        foreach (['1', 'W/"1"', '*', '"1","2"', '"0"', '"01"', '"2147483648"', '"1" garbage'] as $etag) {
            $this->request('DELETE', $path, 0, etag: $etag);
            $this->failure(400, 'INVALID_REQUEST');
        }
        foreach (['createdById' => $this->users[0], 'version' => 1] as $field => $value) {
            $this->request('PUT', $path, 0, [...$update, $field => $value], etag: '"1"');
            $this->failure(400, 'INVALID_REQUEST');
        }
        $this->request('PUT', $path, null, $update, etag: '"1"');
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
        self::assertSame(1, (int) $this->db->fetchOne('SELECT version FROM transfer WHERE id=?', [$manual['id']]));
    }
}
