<?php

declare(strict_types=1);

namespace App\Tests\Debts\Adapter\Http;

use App\Connects\Domain\CanonicalPair;
use App\IdentityAccess\Application\Port\AccessTokenIssuerPort;
use App\Infrastructure\Persistence\Doctrine\DoctrineMergeLedger;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class FinancialHttpTest extends WebTestCase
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
    private function groupExpense(int $first, int $second, int $count = 3): array
    {
        return [
            'title' => 'Dinner', 'description' => null, 'currency' => 'EUR', 'totalAmount' => $first + $second,
            'payers' => [['userId' => $this->users[0], 'amount' => $first], ['userId' => $this->users[1], 'amount' => $second]],
            'participantIds' => array_slice($this->users, 0, $count),
        ];
    }

    /** @param array<string,mixed> $input */
    private function saveGroupExpense(array $input): string
    {
        $key = Uuid::v4()->toRfc4122();
        $this->request('POST', '/api/v1/debts', 0, $input, $key);
        self::assertResponseStatusCodeSame(201);
        $id = $this->body()['id'];
        $this->request('POST', '/api/v1/debts', 0, $input, $key);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($id, $this->body()['id']);

        return $id;
    }

    /** @return array<string,int> */
    private function pendingAmounts(string $debtId, int $viewer): array
    {
        $this->request('GET', '/api/v1/debts/'.$debtId, $viewer);
        self::assertResponseIsSuccessful();
        $map = [];
        foreach ($this->body()['obligations'] as $row) {
            if ($row['remainingAmount'] > 0) {
                $key = $row['debtorId'].'/'.$row['creditorId'];
                self::assertArrayNotHasKey($key, $map);
                $map[$key] = $row['remainingAmount'];
            }
        }

        return $map;
    }

    private function payGroupExpense(string $debtId, int $sender, int $receiver, int $amount): string
    {
        $this->request('GET', '/api/v1/debts/'.$debtId, $sender);
        self::assertResponseIsSuccessful();
        $payer = array_values(array_filter($this->body()['payers'], fn (array $p): bool => $p['user']['id'] === $this->users[$receiver]))[0];
        $path = '/api/v1/connects/'.$payer['connectId'].'/transfers';
        $payment = ['relatedDebtId' => $debtId, 'senderId' => $this->users[$sender], 'receiverId' => $this->users[$receiver], 'currency' => 'EUR', 'amount' => $amount];
        $key = Uuid::v4()->toRfc4122();
        $this->request('POST', $path, $sender, $payment, $key);
        self::assertResponseStatusCodeSame(201);
        $id = $this->body()['id'];
        self::assertSame($debtId, $this->body()['relatedDebtId']);
        $this->request('POST', $path, $sender, $payment, $key);
        self::assertResponseStatusCodeSame(201);
        self::assertSame($id, $this->body()['id']);

        return $id;
    }

    public function testMultiplePayersPreservePaymentAndExcessAfterContributionChange(): void
    {
        [$a, $b, $v] = $this->users;
        $id = $this->saveGroupExpense($this->groupExpense(7000, 5000));
        self::assertEquals([$v.'/'.$a => 3000, $v.'/'.$b => 1000], $this->pendingAmounts($id, 2));
        $payment = $this->payGroupExpense($id, 2, 0, 3000);
        $this->request('PUT', '/api/v1/debts/'.$id, 0, $this->groupExpense(6000, 6000), etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame([$v.'/'.$b => 2000], $this->pendingAmounts($id, 2));
        $this->request('GET', '/api/v1/transfers/'.$payment, 2);
        self::assertSame(3000, $this->body()['amount']);
        self::assertSame(1000, $this->body()['excessAmount']);
        $this->request('GET', '/api/v1/connects/'.$this->body()['connectId'], 2);
        self::assertSame(1000, $this->body()['balanceAmount']);
    }

    public function testMultiplePayersRedirectOneRealPaymentAndUndoIt(): void
    {
        [$a, $b, $v, $g] = $this->users;
        $this->addConnection($a, $g);
        $id = $this->saveGroupExpense($this->groupExpense(4000, 4000, 4));
        $old = $this->pendingAmounts($id, 2);
        self::assertCount(2, $old);
        $receiver = isset($old[$v.'/'.$a]) ? 1 : 0;
        $other = $this->users[1 - $receiver];
        self::assertEquals([$v.'/'.$other => 2000, $g.'/'.$this->users[$receiver] => 2000], $old);
        $payment = $this->payGroupExpense($id, 2, $receiver, 2000);
        self::assertSame([$g.'/'.$other => 2000], $this->pendingAmounts($id, 3));
        self::assertSame(1, (int) $this->db->fetchOne("SELECT COUNT(*) FROM transfer WHERE related_debt_id = ? AND type = 'MANUAL'", [$id]));
        $this->request('DELETE', '/api/v1/transfers/'.$payment, 2, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertEquals($old, $this->pendingAmounts($id, 2));
    }

    public function testMultiplePayersSplitRoundingClosesBothSides(): void
    {
        [$a, $b, $v] = $this->users;
        foreach ([[500, 167], [502, 168]] as [$contribution, $due]) {
            $id = $this->saveGroupExpense($this->groupExpense($contribution, $contribution));
            self::assertEquals([$v.'/'.$a => $due, $v.'/'.$b => $due], $this->pendingAmounts($id, 2));
            $this->payGroupExpense($id, 2, 0, $due);
            $this->payGroupExpense($id, 2, 1, $due);
            self::assertSame([], $this->pendingAmounts($id, 2));
            $this->request('GET', '/api/v1/transfers/balance-summary', 2);
            self::assertSame(0, $this->body()['totalOwedAmount']);
            self::assertSame(0, $this->body()['totalReceivableAmount']);
        }
    }

    public function testMultiplePayersReplaceNonParticipantWithPhotosAfterRepayment(): void
    {
        [$a, $b, $v, $g] = $this->users;
        $this->addConnection($a, $g);
        $photo = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $cmd = $this->groupExpense(6000, 3000);
        $cmd['participantIds'] = [$a, $v];
        $cmd['receipt'] = ['uploadId' => $this->body()['id'], 'lines' => [
            ['name' => 'Tickets', 'amount' => 9000, 'quantity' => '2', 'unitPrice' => 4500, 'assignments' => [$a => null, $v => null]],
        ], 'discount' => 0, 'remainder' => []];
        $id = $this->saveGroupExpense($cmd);
        $path = '/api/v1/debts/'.$id;
        self::assertEquals([$v.'/'.$a => 1500, $v.'/'.$b => 3000], $this->pendingAmounts($id, 1));
        foreach ($this->body()['obligations'] as $row) {
            if ($row['creditorId'] === $a) {
                self::assertNull($row['transferId']);
                self::assertNull($row['connectId']);
            }
        }
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseIsSuccessful();
        $this->request('GET', $path.'/photos/1', 3);
        self::assertResponseStatusCodeSame(404);
        $payment = $this->payGroupExpense($id, 2, 1, 3000);
        $cmd['payers'][1]['userId'] = $g;
        $this->request('PUT', $path, 0, $cmd, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertEquals([$v.'/'.$a => 1500, $v.'/'.$g => 3000], $this->pendingAmounts($id, 3));
        $this->request('GET', $path.'/photos/1', 3);
        self::assertResponseIsSuccessful();
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', $path, 1);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/transfers/'.$payment, 1);
        self::assertResponseIsSuccessful();
        self::assertSame(3000, $this->body()['amount']);
        self::assertFalse($this->body()['debtReference']['isAccessible']);
        $this->request('GET', '/api/v1/connects/'.$this->body()['connectId'], 1);
        self::assertSame(-3000, $this->body()['balanceAmount']);
    }

    public function testMultiplePayersMayMatchSharesAndSwitchWhoOwesWithoutDuplicating(): void
    {
        [$a, $b] = $this->users;
        $id = $this->saveGroupExpense($this->groupExpense(3000, 3000, 2));
        self::assertSame([], $this->pendingAmounts($id, 1));
        self::assertSame([], $this->body()['obligations']);
        $path = '/api/v1/debts/'.$id;
        foreach ([[1000, 9000, $a, $b], [9000, 1000, $b, $a]] as $index => [$first, $second, $from, $to]) {
            $cmd = $this->groupExpense($first, $second, 2);
            $this->request('PUT', $path, 0, $cmd, etag: '"'.($index + 1).'"');
            self::assertResponseIsSuccessful();
            self::assertSame([$from.'/'.$to => 4000], $this->pendingAmounts($id, 0));
            $transfer = $this->body()['obligations'][0]['transferId'];
            $this->request('PUT', $path, 0, $cmd, etag: '"'.($index + 2).'"');
            self::assertResponseIsSuccessful();
            self::assertSame($index + 2, $this->body()['version']);
            self::assertSame($transfer, $this->body()['obligations'][0]['transferId']);
        }
    }

    public function testMultiplePayersMergeCreditsAndSharesWithoutSelfPayment(): void
    {
        [$a, $b, $v] = $this->users;
        $id = $this->saveGroupExpense($this->groupExpense(7000, 5000));
        $payment = $this->payGroupExpense($id, 2, 1, 1000);
        $merge = self::getContainer()->get('test.merge_expenses');
        $affected = $merge->apply($a, $b);
        (new DoctrineMergeLedger($this->db))->apply($a, $b, new DateTimeImmutable());
        $merge->reallocate($affected);
        self::assertSame([$v.'/'.$a => 3000], $this->pendingAmounts($id, 2));
        self::assertSame([12000], array_column($this->body()['payers'], 'amount'));
        $this->request('GET', '/api/v1/transfers/'.$payment, 2);
        self::assertResponseIsSuccessful();
        self::assertSame(1000, $this->body()['creditedAmount']);
        self::assertSame($a, $this->body()['receiver']['id']);
    }

    public function testExtendedSplitsPersistOriginalInputsAndReplayWithoutDuplicateTransfers(): void
    {
        [$author, $boris, $vera] = $this->users;
        foreach ([
            ['percent', 8000, [$author => 50, $boris => 30, $vera => 20], [$author => 4000, $boris => 2400, $vera => 1600]],
            ['parts', 10000, [$author => 2, $boris => 3, $vera => 0], [$author => 4000, $boris => 6000]],
            ['exact', 3000, [$author => 1200, $boris => 1800, $vera => 0], [$author => 1200, $boris => 1800]],
        ] as [$method, $total, $values, $amounts]) {
            $command = array_replace($this->command(), ['totalAmount' => $total, 'split' => ['method' => $method, 'values' => $values]]);
            $key = Uuid::v4()->toRfc4122();
            $this->request('POST', '/api/v1/debts', 0, $command, $key);
            self::assertResponseStatusCodeSame(201);
            $debt = $this->body();
            $this->request('POST', '/api/v1/debts', 0, $command, $key);
            self::assertResponseStatusCodeSame(201);
            self::assertEquals($debt, $this->body());
            $path = '/api/v1/debts/'.$debt['id'];
            $this->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertSame($method, $this->body()['split']['method']);
            self::assertEquals(array_intersect_key($values, $amounts), $this->body()['split']['values']);
            $this->request('GET', $path, 1);
            self::assertResponseIsSuccessful();
            self::assertArrayNotHasKey('split', $this->body());
            $saved = [];
            foreach ($this->body()['participants'] as $person) {
                $saved[$person['user']['id']] = $person['shareAmount'];
            }
            self::assertEquals($amounts, $saved);
            self::assertSame(count($amounts) - 1, (int) $this->db->fetchOne('SELECT count(*) FROM transfer WHERE debt_id=?', [$debt['id']]));
            if (!isset($amounts[$vera])) {
                $this->request('GET', $path, 2);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    public function testExactSplitKeepsZeroShareAuthorAndPayerAndValidatesUnassignedPeople(): void
    {
        [$author, $payer, $person, $stranger] = $this->users;
        $command = array_replace($this->command(), ['payerId' => $payer, 'participantIds' => [$author, $person], 'totalAmount' => 3000, 'split' => ['method' => 'exact', 'values' => [$author => 0, $payer => 0, $person => 3000]]]);
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 1);
        self::assertResponseIsSuccessful();
        self::assertCount(3, $this->body()['participants']);
        $count = (int) $this->db->fetchOne('SELECT count(*) FROM debt');
        foreach ([
            array_replace($command, ['split' => ['method' => 'exact', 'values' => [$author => 0, $payer => 0, $person => 2999]]]),
            array_replace($command, ['participantIds' => [$author, $person, $stranger], 'split' => ['method' => 'exact', 'values' => [$author => 0, $payer => 0, $person => 3000, $stranger => 0]]]),
        ] as $invalid) {
            $this->request('POST', '/api/v1/debts', 0, $invalid, Uuid::v4()->toRfc4122());
            self::assertResponseStatusCodeSame(422);
            self::assertSame($count, (int) $this->db->fetchOne('SELECT count(*) FROM debt'));
        }
    }

    public function testWeightedReceiptRestoresAssignmentsAndOriginal(): void
    {
        [$author, $boris, $vera] = $this->users;
        $photo = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $receipt = ['uploadId' => $this->body()['id'], 'lines' => [
            ['name' => 'Pizza', 'quantity' => '1', 'amount' => 1200, 'method' => 'parts', 'assignments' => [$author => 1, $boris => 3, $vera => 0]],
            ['name' => 'Water', 'quantity' => '1', 'amount' => 400, 'assignments' => [$author => null, $boris => null]],
        ], 'discount' => 0, 'remainder' => []];
        $cmd = array_replace($this->command(), ['totalAmount' => 1600, 'currency' => 'EUR', 'receipt' => $receipt]);
        $this->request('POST', '/api/v1/debts', 0, $cmd, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        $this->request('GET', $path, 0);
        self::assertResponseIsSuccessful();
        self::assertSame('parts', $this->body()['receipt']['lines'][0]['method']);
        self::assertEquals([$author => 1, $boris => 3], $this->body()['receipt']['lines'][0]['assignments']);
        self::assertEquals([$author => 500, $boris => 1100], array_column(array_map(static fn (array $p): array => ['id' => $p['user']['id'], 'amount' => $p['shareAmount']], $this->body()['participants']), 'amount', 'id'));
        $this->request('GET', $path, 1);
        self::assertResponseIsSuccessful();
        self::assertEquals([$author => null, $boris => null], $this->body()['receipt']['lines'][0]['assignments']);
        self::assertArrayNotHasKey('method', $this->body()['receipt']['lines'][0]);
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseIsSuccessful();
        $this->request('GET', $path.'/photos/1', 2);
        self::assertResponseStatusCodeSame(404);
    }

    public function testFreeItemsExcludeZeroWeightsButKeepGiftRecipients(): void
    {
        [$author, $boris, $vera] = $this->users;
        $photo = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $receipt = ['uploadId' => $this->body()['id'], 'lines' => [
            ['name' => 'Pizza', 'quantity' => '1', 'amount' => 1200, 'assignments' => [$author => null, $boris => null]],
            ['name' => 'Gift', 'quantity' => '1', 'amount' => 0, 'method' => 'percent', 'assignments' => [$author => 100, $vera => 0]],
            ['name' => 'Water', 'quantity' => '1', 'amount' => 0, 'method' => 'parts', 'assignments' => [$boris => 1, $vera => 0]],
            ['name' => 'Sample', 'quantity' => '1', 'amount' => 0, 'method' => 'exact', 'assignments' => [$boris => 0]],
        ], 'discount' => 0, 'remainder' => []];
        $cmd = array_replace($this->command(), ['totalAmount' => 1200, 'currency' => 'EUR', 'receipt' => $receipt]);
        $this->request('POST', '/api/v1/debts', 0, $cmd, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        $this->request('GET', $path.'/photos/1', 2);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', $path, 2);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', $path, 0);
        self::assertResponseIsSuccessful();
        self::assertCount(2, $this->body()['participants']);
        $lines = $this->body()['receipt']['lines'];
        self::assertSame([$author => 100], $lines[1]['assignments']);
        self::assertSame([$boris => 1], $lines[2]['assignments']);
        self::assertSame([$boris => 0], $lines[3]['assignments']);
    }

    public function testReceiptUploadsRejectInvalidPhotosAndReplayOneDraft(): void
    {
        $path = '/api/v1/debts/receipt-uploads';
        $image = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        foreach ([[], array_fill(0, 4, $image), ['data:image/png;base64,YQ==']] as $photos) {
            $this->request('POST', $path, 0, ['photos' => $photos], Uuid::v4()->toRfc4122());
            self::assertResponseStatusCodeSame(422);
        }
        $before = array_map(fn (string $table): int => (int) $this->db->fetchOne('SELECT count(*) FROM '.$table), ['debt', 'connect', 'transfer']);
        foreach ([1, 3] as $count) {
            $key = Uuid::v4()->toRfc4122();
            $body = ['photos' => array_fill(0, $count, $image)];
            $this->request('POST', $path, 0, $body, $key);
            self::assertResponseStatusCodeSame(202);
            $first = $this->body();
            $this->request('POST', $path, 0, $body, $key);
            self::assertSame($first, $this->body());
            $this->request('GET', $path.'/'.$first['id'], 1);
            self::assertResponseStatusCodeSame(404);
        }
        self::assertSame($before, array_map(fn (string $table): int => (int) $this->db->fetchOne('SELECT count(*) FROM '.$table), ['debt', 'connect', 'transfer']));
    }

    public function testDetachingDraftPhotosIsPrivateAndKeepsTheOtherPhotoNumbers(): void
    {
        $path = '/api/v1/debts/receipt-uploads';
        $image = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', $path, 0, ['photos' => [$image, $image]], Uuid::v4()->toRfc4122());
        $draft = $path.'/'.$this->body()['id'];

        $this->request('DELETE', $draft.'/photos/1', 1);
        self::assertResponseStatusCodeSame(404);
        $this->request('DELETE', $draft.'/photos/1', 0);
        self::assertResponseStatusCodeSame(204);
        $this->request('DELETE', $draft.'/photos/1', 0);
        self::assertResponseStatusCodeSame(204);
        $this->request('GET', $draft.'/photos/1', 0);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', $draft.'/photos/2', 0);
        self::assertSame($image, $this->body()['image']);
        $this->request('GET', $draft, 0);
        self::assertSame([2], $this->body()['photos']);

        $this->request('DELETE', $draft.'/photos/2', 0);
        self::assertResponseStatusCodeSame(204);
        $this->request('GET', $draft, 0);
        self::assertSame([], $this->body()['photos']);
    }

    public function testCreateAndReadReceiptWithIndividualShares(): void
    {
        $image = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$image]], Uuid::v4()->toRfc4122());
        $upload = $this->body()['id'];
        [$anna, $boris] = $this->users;
        $line = static fn (string $name, int $amount, array $assignments): array => ['name' => $name, 'quantity' => '1', 'unitPrice' => $amount, 'amount' => $amount, 'assignments' => $assignments];
        $lines = [$line('Soup', 800, [$anna => null]), $line('Pasta', 1200, [$boris => null]), $line('Bread', 400, [$anna => null, $boris => null])];
        $receipt = ['uploadId' => $upload, 'lines' => $lines, 'discount' => 0, 'remainder' => []];
        $command = array_replace($this->command(), ['totalAmount' => 2400, 'receipt' => $receipt]);
        $key = Uuid::v4()->toRfc4122();
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(422);
        $command['currency'] = 'EUR';
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        self::assertSame(2, $debt['participantCount']);
        self::assertSame(1400, (int) $this->db->fetchOne('SELECT amount FROM transfer WHERE debt_id=? AND receiver_id=?', [$debt['id'], $boris]));
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertSame($debt['id'], $this->body()['id']);
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 1);
        self::assertEquals($lines, $this->body()['receipt']['lines']);
        self::assertSame([1], $this->body()['receipt']['photos']);
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 2);
        self::assertResponseStatusCodeSame(404);
        $path = '/api/v1/debts/'.$debt['id'];
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseIsSuccessful();
        self::assertSame($image, $this->body()['image']);
        $this->request('GET', $path.'/photos/1', 2);
        self::assertResponseStatusCodeSame(404);
        $this->request('DELETE', $path.'/photos/1', 1, etag: '"1"');
        self::assertResponseStatusCodeSame(403);

        unset($command['payerId']);
        $command['receipt']['lines'][1]['assignments'] = [$anna => null, $boris => null];
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->body()['version']);
        self::assertSame(800, (int) $this->db->fetchOne('SELECT amount FROM transfer WHERE debt_id=? AND receiver_id=?', [$debt['id'], $boris]));
        $this->request('PUT', $path, 0, $command, etag: '"2"');
        self::assertSame(2, $this->body()['version']);
        $this->request('DELETE', $path.'/photos/1', 0, etag: '"1"');
        self::assertResponseStatusCodeSame(409);
        $this->request('DELETE', $path.'/photos/1', 0, etag: '"2"');
        self::assertResponseIsSuccessful();
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseStatusCodeSame(404);
    }

    public function testCreateAndReviseItemsWithoutReceiptPhotos(): void
    {
        [$author, $peer] = $this->users;
        $line = ['name' => 'Coffee', 'quantity' => '1', 'unitPrice' => 1000, 'amount' => 1000, 'assignments' => [$author => null, $peer => null]];
        $receipt = ['uploadId' => null, 'lines' => [$line], 'discount' => 0, 'remainder' => []];
        $command = array_replace($this->command(), ['totalAmount' => 1000, 'currency' => 'EUR', 'participantIds' => [$peer], 'receipt' => $receipt]);
        $key = Uuid::v4()->toRfc4122();

        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        self::assertSame([], $debt['receipt']['photos']);
        self::assertNull($debt['receipt']['uploadId']);
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertSame($debt['id'], $this->body()['id']);

        $path = '/api/v1/debts/'.$debt['id'];
        $this->request('GET', $path, 1);
        self::assertResponseIsSuccessful();
        self::assertEquals([$line], $this->body()['receipt']['lines']);
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseStatusCodeSame(404);

        unset($command['payerId']);
        $command['receipt']['lines'][0]['assignments'] = [$peer => null];
        $this->request('PUT', $path, 0, $command, etag: '"1"');
        self::assertResponseIsSuccessful();
        self::assertSame(2, $this->body()['version']);
        self::assertEquals([$peer => null], $this->body()['receipt']['lines'][0]['assignments']);
        self::assertSame([], $this->body()['receipt']['photos']);
    }

    public function testExactDinarSplitReconcilesAnExistingEuroPaymentAcrossEdits(): void
    {
        [$payer, $boris, $vera] = $this->users;
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $command = array_replace($this->command(), [
            'currency' => 'RSD', 'manualRate' => '120', 'totalAmount' => 150000,
            'split' => ['method' => 'exact', 'values' => [$payer => 0, $boris => 120000, $vera => 30000]],
        ]);
        $this->request('POST', '/api/v1/debts', 0, $command, $key());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $member = array_values(array_filter($debt['participants'], static fn (array $p): bool => $p['user']['id'] === $boris))[0];
        $share = $member['transferId'];
        $this->request('POST', '/api/v1/connects/'.$member['connectId'].'/transfers', 1, ['senderId' => $boris, 'receiverId' => $payer, 'amount' => 500, 'currency' => 'EUR', 'manualRate' => '120', 'relatedTransferId' => $share], $key());
        self::assertResponseStatusCodeSame(201);
        $payment = $this->body()['id'];
        $path = '/api/v1/debts/'.$debt['id'];
        unset($command['payerId']);
        foreach ([[90000, 30000, 0], [48000, 0, 100], [0, null, null]] as $index => [$amount, $remaining, $excess]) {
            $command['split']['values'][$boris] = $amount;
            $command['split']['values'][$payer] = 120000 - $amount;
            $this->request('PUT', $path, 0, $command, etag: '"'.($index + 1).'"');
            self::assertResponseIsSuccessful();
            $this->request('GET', '/api/v1/transfers/'.$payment, 1);
            self::assertResponseIsSuccessful();
            self::assertSame($payment, $this->body()['id']);
            self::assertSame($share, $this->body()['relatedTransferId']);
            self::assertSame('120', $this->body()['settlementRate']);
            self::assertSame($remaining, $this->body()['shareRemainingAmount']);
            self::assertSame($excess, $this->body()['excessAmount']);
        }
        $this->request('GET', $path, 1);
        self::assertResponseStatusCodeSame(404);
    }

    public function testChangingOnlyReceiptAssignmentsReconcilesOneHistoricalPayment(): void
    {
        [$payer, $boris, $vera] = $this->users;
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => ['data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'))]], $key());
        $upload = $this->body()['id'];
        $line = static fn (int $amount, string $user): array => ['amount' => $amount, 'name' => 'Kafa', 'quantity' => '1', 'unitPrice' => $amount, 'assignments' => [$user => null]];
        $lines = [$line(30000, $boris), $line(42000, $boris), $line(48000, $boris), $line(100, $vera)];
        $cmd = array_replace($this->command(), ['currency' => 'RSD', 'manualRate' => '120', 'totalAmount' => 120100, 'receipt' => ['uploadId' => $upload, 'lines' => $lines, 'discount' => 0, 'remainder' => []]]);
        $this->request('POST', '/api/v1/debts', 0, $cmd, $key());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $part = array_values(array_filter($debt['participants'], static fn (array $p): bool => $p['user']['id'] === $boris))[0];
        self::assertSame(1000, $part['equivalentAmount']);
        $share = $part['transferId'];
        $path = '/api/v1/debts/'.$debt['id'];
        $this->request('POST', '/api/v1/connects/'.$part['connectId'].'/transfers', 1, ['senderId' => $boris, 'receiverId' => $payer, 'amount' => 500, 'currency' => 'EUR', 'manualRate' => '120', 'relatedTransferId' => $share], $key());
        self::assertResponseStatusCodeSame(201);
        $payment = $this->body()['id'];
        unset($cmd['payerId']);
        foreach ([[30000, 0], [0, 100], [null, null]] as $i => [$remaining, $excess]) {
            $cmd['receipt']['lines'][$i]['assignments'] = [$payer => null];
            $this->request('PUT', $path, 0, $cmd, etag: '"'.($i + 1).'"');
            self::assertResponseIsSuccessful();
            $this->request('GET', '/api/v1/transfers/'.$payment, 1);
            self::assertSame($share, $this->body()['relatedTransferId']);
            self::assertSame(500, $this->body()['amount']);
            self::assertSame($excess, $this->body()['excessAmount']);
            if (null !== $remaining) {
                $this->request('GET', '/api/v1/transfers/'.$share, 1);
                self::assertSame($remaining, $this->body()['remainingAmount']);
            }
        }
        $this->request('GET', '/api/v1/connects/'.$part['connectId'], 1);
        self::assertSame(500, $this->body()['balanceAmount']);
        $this->request('GET', $path.'/photos/1', 1);
        self::assertResponseStatusCodeSame(404);
    }

    public function testReceiptRollbackAndZeroShareAuthor(): void
    {
        [$author, $payer, $person] = $this->users;
        $photo = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 1, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $receipt = ['uploadId' => $this->body()['id'], 'lines' => [['name' => 'Kafa', 'quantity' => '1', 'amount' => 60000, 'assignments' => [$person => null]]], 'discount' => 0, 'remainder' => []];
        $cmd = array_replace($this->command(), ['payerId' => $payer, 'participantIds' => [$author, $person], 'currency' => 'RSD', 'totalAmount' => 60000, 'receipt' => $receipt]);
        $previous = (int) $this->db->fetchOne('SELECT count(*) FROM debt');
        $this->request('POST', '/api/v1/debts', 0, $cmd, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(404);
        self::assertSame($previous, (int) $this->db->fetchOne('SELECT count(*) FROM debt'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $cmd['receipt']['uploadId'] = $this->body()['id'];
        $this->request('POST', '/api/v1/debts', 0, array_replace($cmd, ['currency' => 'ZZZ']), Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(422);
        self::assertSame($previous, (int) $this->db->fetchOne('SELECT count(*) FROM debt'));
        $this->request('POST', '/api/v1/debts', 0, $cmd, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $member = array_values(array_filter($debt['participants'], static fn (array $p): bool => $p['isAuthor']))[0];
        self::assertSame(0, $member['shareAmount']);
        self::assertNull($member['transferId']);
        $this->request('GET', '/api/v1/debts/'.$debt['id'].'/photos/1', 1);
        self::assertResponseIsSuccessful();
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
    private function create(): array
    {
        $this->request('POST', '/api/v1/debts', 0, $this->command(), Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);

        return $this->body();
    }

    public function testCurrencyOptionsRankOnlyTheViewersOwnSavedCurrencies(): void
    {
        $this->db->update('app_user', ['currency' => 'JPY'], ['id' => $this->users[0]]);
        $this->request('POST', '/api/v1/debts', 0, $this->command() + ['currency' => 'RSD'], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        $this->db->update('debt', ['created_at' => '2026-10-06'], ['id' => $debt['id']]);
        $pair = new CanonicalPair($this->users[0], $this->users[1]);
        $connect = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id = ? AND second_user_id = ?', [$pair->first, $pair->second]);
        self::assertIsString($connect);
        foreach (['CAD', 'USD', 'EUR', 'JPY', 'HUF', 'USD'] as $i => $currency) {
            $id = $this->addManualTransfer($connect, $this->users[0], $this->users[1], 100);
            $this->db->update('transfer', ['currency' => $currency, 'created_at' => '2026-10-0'.($i + 1)], ['id' => $id]);
        }
        $this->request('GET', '/api/v1/currencies/options');
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(json_encode(['JPY', 'RSD', 'USD', 'HUF', 'EUR', 'CAD', 'KWD'], JSON_THROW_ON_ERROR), (string) $this->client->getResponse()->getContent());

        $this->request('GET', '/api/v1/currencies/options', 1);
        self::assertResponseIsSuccessful();
        self::assertJsonStringEqualsJsonString(json_encode(['EUR', 'CAD', 'HUF', 'JPY', 'KWD', 'RSD', 'USD'], JSON_THROW_ON_ERROR), (string) $this->client->getResponse()->getContent());
    }

    public function testMergedConnectionsKeepExternalLedgerAndHideInternalOperations(): void
    {
        [$primary, $joined, $friend, $other] = $this->users;
        $keptPair = new CanonicalPair($primary, $friend);
        $kept = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id = ? AND second_user_id = ?', [$keptPair->first, $keptPair->second]);
        $innerPair = new CanonicalPair($primary, $joined);
        $inner = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id = ? AND second_user_id = ?', [$innerPair->first, $innerPair->second]);
        self::assertIsString($kept);
        self::assertIsString($inner);
        $mergedPair = $this->addConnection($joined, $friend);
        $unrelated = $this->addConnection($friend, $other);
        $firstTransfer = $this->addManualTransfer($kept, $friend, $primary, 2000);
        $secondTransfer = $this->addManualTransfer($mergedPair, $joined, $friend, 5000);
        $innerTransfer = $this->addManualTransfer($inner, $primary, $joined, 1500);
        $otherTransfer = $this->addManualTransfer($unrelated, $friend, $other, 900);

        (new DoctrineMergeLedger($this->db))->apply($primary, $joined, new DateTimeImmutable());

        $this->request('GET', '/api/v1/connects/'.$kept);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(3000, $this->body()['balanceAmount']);
        $this->request('GET', '/api/v1/connects/'.$kept, 2);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(-3000, $this->body()['balanceAmount']);
        $this->request('GET', '/api/v1/connects/'.$kept.'/transfers', 2);
        self::assertResponseStatusCodeSame(200);
        $history = array_column($this->body()['items'], null, 'id');
        self::assertCount(2, $history);
        self::assertSame($friend, $history[$firstTransfer]['sender']['id']);
        self::assertSame($primary, $history[$secondTransfer]['sender']['id']);
        $this->request('GET', '/api/v1/connects/'.$mergedPair, 2);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/connects/'.$inner);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/transfers/'.$innerTransfer);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/transfers/'.$otherTransfer, 3);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(900, $this->body()['amount']);
    }

    public function testManualReferenceFollowsTheCombinedShare(): void
    {
        [$primary, $joined, $payer] = $this->users;
        $source = $this->addConnection($joined, $payer);
        $this->request('POST', '/api/v1/debts', 2, [
            'title' => 'Shared meal', 'description' => null, 'totalAmount' => 6000, 'payerId' => $payer,
            'participantIds' => [$primary, $joined], 'includePayerInSplit' => true,
        ], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body()['id'];
        $shares = array_column($this->db->fetchAllAssociative('SELECT receiver_id, id FROM transfer WHERE debt_id = ?', [$debt]), 'id', 'receiver_id');
        $manual = $this->addManualTransfer($source, $joined, $payer, 500);
        $this->db->update('transfer', ['related_transfer_id' => $shares[$joined]], ['id' => $manual]);

        self::getContainer()->get('test.merge_expenses')->apply($primary, $joined);
        (new DoctrineMergeLedger($this->db))->apply($primary, $joined, new DateTimeImmutable());

        $this->request('GET', '/api/v1/transfers/'.$manual, 2);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($shares[$primary], $this->body()['relatedTransferId']);
        self::assertSame($primary, $this->body()['sender']['id']);
    }

    private function addConnection(string $left, string $right): string
    {
        $pair = new CanonicalPair($left, $right);
        $id = Uuid::v4()->toRfc4122();
        $this->db->insert('connect', ['id' => $id, 'first_user_id' => $pair->first, 'second_user_id' => $pair->second, 'created_at' => '2026-10-01 00:00:00+00']);

        return $id;
    }

    private function addManualTransfer(string $connect, string $sender, string $receiver, int $amount): string
    {
        $id = Uuid::v4()->toRfc4122();
        $this->db->insert('transfer', [
            'id' => $id, 'connect_id' => $connect, 'sender_id' => $sender, 'receiver_id' => $receiver,
            'amount' => $amount, 'type' => 'MANUAL', 'created_by_id' => $sender, 'created_at' => '2026-10-01 00:00:00+00',
        ]);

        return $id;
    }

    public function testMergedSharesAgreeInExpenseDetailsHistoryAndBalance(): void
    {
        $debt = $this->create();
        $id = $debt['id'];
        self::assertIsString($id);
        $merge = self::getContainer()->get('test.merge_expenses');
        $merge->apply($this->users[1], $this->users[2]);

        $this->request('GET', '/api/v1/debts/'.$id);
        self::assertResponseStatusCodeSame(200);
        $body = $this->body();
        self::assertNull($body['shareAmount']);
        self::assertSame(2, $body['participantCount']);
        $amounts = array_column($body['participants'], 'shareAmount');
        sort($amounts, SORT_NUMERIC);
        self::assertSame([334, 668], $amounts);

        $this->request('GET', '/api/v1/transfers?direction=outgoing');
        self::assertResponseStatusCodeSame(200);
        self::assertSame([668], array_column($this->body()['items'], 'amount'));
        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 0, 'totalReceivableAmount' => 668], $this->body());

        $this->request('GET', '/api/v1/debts/'.$id, 2);
        self::assertResponseStatusCodeSame(404);
    }

    public function testBalanceSummaryIsPrivateEmptyAndRejectsQueryOverrides(): void
    {
        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 0, 'totalReceivableAmount' => 0], $this->body());
        $this->request('GET', '/api/v1/transfers/balance-summary?userId='.$this->users[1]);
        $this->failure(400, 'INVALID_REQUEST');
        $this->request('GET', '/api/v1/transfers/balance-summary', null);
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
        $this->client->request('GET', '/api/v1/transfers/balance-summary', server: ['HTTP_AUTHORIZATION' => 'Bearer invalid']);
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
    }

    private function addGuest(?string $guest = null): string
    {
        $guest ??= Uuid::v4()->toRfc4122();
        $this->db->insert('app_user', ['id' => $guest, 'name' => 'Guest Boris', 'guest_owner_id' => $this->users[0], 'is_active' => 1, 'created_at' => '2026-12-19 00:00:00+00']);
        $this->addConnection($this->users[0], $guest);

        return $guest;
    }

    public function testGuestPayerAndRepaymentAreVisibleInOwnerBalanceAndHistory(): void
    {
        $owner = $this->users[0];
        $guest = $this->addGuest();
        $brief = ['id' => $guest, 'name' => 'Guest Boris', 'isActive' => true, 'isGuest' => true];
        $this->request('GET', '/api/v1/debt-people?q=Boris');
        self::assertEquals([$brief + ['email' => null]], $this->body()['items']);
        $command = array_replace($this->command(), ['payerId' => $guest, 'participantIds' => [$owner], 'totalAmount' => 3000]);
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        self::assertSame($brief, $debt['payer']);
        self::assertArrayNotHasKey('isGuest', $debt['createdBy']);
        $participants = array_column($debt['participants'], null, 'isPayer');
        self::assertSame($brief, $participants[1]['user']);
        $connect = '/api/v1/connects/'.$participants[1]['connectId'];
        $this->request('GET', $connect);
        self::assertSame($brief, $this->body()['otherUser']);
        self::assertTrue($this->body()['canManageGuest']);
        self::assertTrue($this->body()['canCreateDebt']);
        self::assertSame(-1500, $this->body()['balanceAmount']);

        $payment = ['senderId' => $owner, 'receiverId' => $guest, 'amount' => 1000, 'relatedTransferId' => $participants[0]['transferId']];
        $this->request('POST', $connect.'/transfers', 0, $payment, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        self::assertSame($brief, $this->body()['receiver']);
        $this->request('GET', $connect);
        self::assertSame(-500, $this->body()['balanceAmount']);
        $this->request('GET', $connect.'/transfers');
        $history = array_column($this->body()['items'], null, 'type');
        self::assertSame($brief, $history['DEBT_SHARE']['sender']);
        self::assertSame(500, $history['DEBT_SHARE']['remainingAmount']);
        self::assertSame($owner, $history['MANUAL']['createdBy']['id']);
    }

    public function testAutomaticGuestConnectionAllowsOnlyOwnPairPaymentsAndKeepsExpenseHistory(): void
    {
        [$owner, $peer] = $this->users;
        $guest = $this->addGuest();
        $input = $this->groupExpense(7000, 5000, 2);
        $input['payers'][1]['userId'] = $guest;
        $input['participantIds'][] = $guest;
        $input['receipt'] = ['uploadId' => null, 'discount' => 0, 'remainder' => [], 'lines' => [
            ['name' => 'Dinner', 'quantity' => '1', 'amount' => 12000, 'assignments' => [$owner => null, $guest => null, $peer => null]],
        ]];
        $debt = $this->saveGroupExpense($input);
        self::assertEquals([$peer.'/'.$owner => 3000, $peer.'/'.$guest => 1000], $this->pendingAmounts($debt, 1));
        $payer = $this->body()['payers'][1];
        self::assertTrue($payer['user']['isGuest']);
        $connect = '/api/v1/connects/'.$payer['connectId'];
        $this->request('GET', $connect, 1);
        self::assertArrayNotHasKey('canManageGuest', $this->body());
        self::assertFalse($this->body()['canCreateDebt']);
        self::assertTrue($this->body()['canCreateTransfer']);
        self::assertSame(-1000, $this->body()['balanceAmount']);
        $this->request('GET', $connect.'/transfers', 0);
        $this->failure(404, 'RESOURCE_NOT_FOUND');
        $this->request('POST', $connect.'/transfers', 1, ['senderId' => $peer, 'receiverId' => $guest, 'amount' => 1000, 'relatedDebtId' => $debt], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        self::assertSame([$peer.'/'.$owner => 3000], $this->pendingAmounts($debt, 1));
        $this->request('POST', $connect.'/transfers', 1, ['senderId' => $guest, 'receiverId' => $peer, 'amount' => 250], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        self::assertSame($peer, $this->body()['createdBy']['id']);
        self::assertTrue($this->body()['sender']['isGuest']);
        self::assertTrue($this->body()['canEdit']);
        $this->request('GET', $connect.'/transfers', 1);
        self::assertCount(3, $this->body()['items']);
    }

    public function testGuestReceiptAssignmentsCanBeRevisedAndRemovedWithoutLosingContribution(): void
    {
        $owner = $this->users[0];
        $guest = $this->addGuest();
        $input = [
            'title' => 'Lunch', 'currency' => 'EUR', 'totalAmount' => 3000,
            'participantIds' => [$owner, $guest], 'payers' => [['userId' => $guest, 'amount' => 3000]],
            'receipt' => [
                'uploadId' => null, 'discount' => 0,
                'lines' => [['name' => 'Pizza', 'quantity' => '1', 'amount' => 2000, 'method' => 'percent', 'assignments' => [$owner => 25, $guest => 75]]],
                'remainderMethod' => 'parts', 'remainder' => [$owner => 3, $guest => 1],
            ],
        ];
        $path = '/api/v1/debts/'.$this->saveGroupExpense($input);
        $this->request('GET', $path);
        self::assertEquals($input['receipt'] + ['photos' => []], $this->body()['receipt']);
        self::assertEqualsCanonicalizing([1250, 1750], array_column($this->body()['participants'], 'shareAmount'));

        $input['receipt']['lines'][0]['method'] = 'exact';
        $input['receipt']['lines'][0]['assignments'] = [$owner => 1000, $guest => 1000];
        $this->request('PUT', $path, 0, $input, etag: '"1"');
        self::assertResponseIsSuccessful();
        $this->request('GET', $path);
        self::assertEquals($input['receipt'] + ['photos' => []], $this->body()['receipt']);
        $input['participantIds'] = [$owner];
        $input['receipt']['lines'][0]['assignments'] = [$owner => 2000];
        $input['receipt']['remainder'] = [$owner => 1];
        $this->request('PUT', $path, 0, $input, etag: '"2"');
        self::assertResponseIsSuccessful();
        $this->request('GET', $path);
        self::assertSame([$owner], array_column(array_column($this->body()['participants'], 'user'), 'id'));
        self::assertSame($guest, $this->body()['payers'][0]['user']['id']);
        self::assertTrue($this->body()['payers'][0]['user']['isGuest']);
        self::assertSame(3000, $this->body()['obligations'][0]['remainingAmount']);
    }

    public function testAutomaticConnectionDoesNotAllowSelectionOfAnotherUsersGuest(): void
    {
        [$owner, $peer] = $this->users;
        $guest = $this->addGuest();
        $shared = array_replace($this->command(), ['participantIds' => [$peer, $guest]]);
        $this->request('POST', '/api/v1/debts', 0, $shared, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $this->request('GET', '/api/v1/debt-people?ids='.$guest.'&debtId='.$this->body()['id']);
        self::assertSame([$guest], array_column($this->body()['items'], 'id'));
        foreach (['q=Boris', 'ids='.$guest] as $query) {
            $this->request('GET', '/api/v1/debt-people?'.$query, 1);
            self::assertResponseIsSuccessful();
            self::assertSame([], $this->body()['items']);
        }

        $valid = ['title' => 'Lunch', 'currency' => 'EUR', 'totalAmount' => 1200, 'participantIds' => [$owner, $peer], 'payers' => [['userId' => $peer, 'amount' => 1200]]];
        $this->request('POST', '/api/v1/debts', 1, $valid, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        foreach ([
            ['participantIds' => [$owner, $peer, $guest]],
            ['payers' => [['userId' => $guest, 'amount' => 1200]]],
            ['payers' => [['userId' => $peer, 'amount' => 700], ['userId' => $guest, 'amount' => 500]]],
        ] as $changes) {
            $input = array_replace($valid, $changes);
            $this->request('POST', '/api/v1/debts', 1, $input, Uuid::v4()->toRfc4122());
            $this->failure(422, 'INVALID_PARTICIPANT');
            $this->request('PUT', $path, 1, $input, etag: '"1"');
            $this->failure(422, 'INVALID_PARTICIPANT');
        }
        $valid['receipt'] = ['uploadId' => null, 'discount' => 0, 'remainder' => [], 'lines' => [
            ['name' => 'Soup', 'quantity' => '1', 'amount' => 1200, 'method' => 'exact', 'assignments' => [$owner => 600, $peer => 600]],
        ]];
        $this->request('POST', '/api/v1/debts', 1, $valid, Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $path = '/api/v1/debts/'.$this->body()['id'];
        $valid['participantIds'][] = $guest;
        foreach ([0, 600] as $amount) {
            $valid['receipt']['lines'][0]['assignments'] = [$owner => 600, $peer => 600 - $amount, $guest => $amount];
            $this->request('POST', '/api/v1/debts', 1, $valid, Uuid::v4()->toRfc4122());
            $this->failure(422, 'INVALID_PARTICIPANT');
            $this->request('PUT', $path, 1, $valid, etag: '"1"');
            $this->failure(422, 'INVALID_PARTICIPANT');
        }
    }

    private function linkGuestToAccount(string $guest, int $candidate, ?string $privateExpense = null): void
    {
        $sessions = [];
        foreach ($this->users as $user) {
            $session = Uuid::v4()->toRfc4122();
            $this->db->insert('user_session', [
                'id' => $session, 'user_id' => $user, 'refresh_token_hash' => $session,
                'created_at' => (new DateTimeImmutable('-1 hour'))->format(DATE_ATOM),
                'expires_at' => (new DateTimeImmutable('+1 day'))->format(DATE_ATOM),
            ]);
            $sessions[] = self::getContainer()->get(AccessTokenIssuerPort::class)->issue($user, $session)->accessToken;
        }
        $this->access = $sessions;
        $path = '/api/v1/guests/'.$guest;
        $this->request('POST', $path.'/invitations');
        self::assertResponseStatusCodeSame(200);
        $this->request('POST', '/api/v1/guest-invitations/claim', $candidate, ['token' => $this->body()['token']]);
        self::assertResponseStatusCodeSame(200);
        $claim = $this->body();
        if (null !== $privateExpense) {
            foreach (['', '/photos/1'] as $resource) {
                $this->request('GET', '/api/v1/debts/'.$privateExpense.$resource, $candidate);
                self::assertResponseStatusCodeSame(404);
            }
        }

        $this->request('POST', $path.'/confirm', 0, ['claimId' => $claim['claimId'], 'verificationCode' => $claim['verificationCode']]);
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['status' => 'linked'], $this->body());
        $this->request('GET', '/api/v1/guests');
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/debt-people?ids='.$guest);
        self::assertSame([], $this->body()['items']);
    }

    public function testGuestLinkPreservesWhichCreditorIsOwedWhenAmountsTie(): void
    {
        [$owner, $first, $second, $payer] = $this->users;
        $peer = min($first, $second);
        $candidate = max($first, $second);
        $viewer = $candidate === $first ? 1 : 2;
        $guest = $this->addGuest('00000000-0000-4000-8000-000000000001');
        $this->addConnection($owner, $payer);
        $expected = [];
        // Ties affect both the recipient and the allocation of an extra cent.
        foreach ([[4000, 4000], [202, 200]] as [$left, $right]) {
            $expense = $this->groupExpense($left, $right);
            $expense['payers'][1]['userId'] = $payer;
            $expense['participantIds'] = [$owner, $payer, $peer, $guest];
            $id = $this->saveGroupExpense($expense);
            $before = $this->pendingAmounts($id, 0);
            self::assertGreaterThanOrEqual(2, count($before));
            foreach ($before as $direction => $amount) {
                $expected[$id][str_replace($guest, $candidate, $direction)] = $amount;
            }
        }
        $this->linkGuestToAccount($guest, $viewer);
        foreach ($expected as $id => $directions) {
            self::assertEquals($directions, $this->pendingAmounts($id, 0));
        }
    }

    public function testGuestLinkKeepsPaidReceiptAndExistingAccountHistoryPrivate(): void
    {
        [$owner, $peer, $candidate] = $this->users;
        $guest = $this->addGuest();
        $this->request('GET', '/api/v1/connects', 2);
        $existing = $this->body()['items'][0]['id'];
        $prior = $this->addManualTransfer($existing, $owner, $candidate, 700);
        $photo = 'data:image/png;base64,'.base64_encode((string) file_get_contents(__DIR__.'/../../receipts/coffee-1.png'));
        $this->request('POST', '/api/v1/debts/receipt-uploads', 0, ['photos' => [$photo]], Uuid::v4()->toRfc4122());
        $input = $this->groupExpense(7000, 5000, 2);
        $input['payers'][1]['userId'] = $guest;
        $input['participantIds'][] = $guest;
        $input['receipt'] = ['uploadId' => $this->body()['id'], 'discount' => 0, 'remainder' => [], 'lines' => [
            ['name' => 'Dinner', 'quantity' => '1', 'amount' => 12000, 'assignments' => [$owner => null, $guest => null, $peer => null]],
        ]];
        $id = $this->saveGroupExpense($input);
        self::assertEquals([$peer.'/'.$owner => 3000, $peer.'/'.$guest => 1000], $this->pendingAmounts($id, 1));
        $pair = $this->body()['payers'][1]['connectId'];
        $this->request('POST', '/api/v1/connects/'.$pair.'/transfers', 1, [
            'senderId' => $peer, 'receiverId' => $guest, 'amount' => 1000, 'relatedDebtId' => $id,
        ], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $payment = $this->body()['id'];
        $this->linkGuestToAccount($guest, 2, $id);

        self::assertSame([$peer.'/'.$owner => 3000], $this->pendingAmounts($id, 2));
        $detail = $this->body();
        self::assertSame([7000, 5000], array_column($detail['payers'], 'amount'));
        self::assertSame($candidate, $detail['payers'][1]['user']['id']);
        self::assertArrayNotHasKey('isGuest', $detail['payers'][1]['user']);
        self::assertSame([4000, 4000, 4000], array_column($detail['participants'], 'shareAmount'));
        self::assertEquals([$owner => null, $peer => null, $candidate => null], $detail['receipt']['lines'][0]['assignments']);
        $this->request('GET', '/api/v1/debts/'.$id.'/photos/1', 2);
        self::assertResponseIsSuccessful();
        $this->request('GET', '/api/v1/transfers/'.$prior, 2);
        self::assertSame($existing, $this->body()['connectId']);
        self::assertSame(700, $this->body()['amount']);
        $this->request('GET', '/api/v1/connects/'.$pair.'/transfers', 2);
        $history = array_values(array_filter($this->body()['items'], static fn (array $row): bool => 'MANUAL' === $row['type']));
        self::assertCount(1, $history);
        self::assertSame($payment, $history[0]['id']);
        self::assertSame($candidate, $history[0]['receiver']['id']);
        self::assertSame($peer, $history[0]['createdBy']['id']);
        $this->request('GET', '/api/v1/transfers/'.$payment, 0);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/connects/'.$pair.'/transfers', 0);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/connects/'.$existing);
        self::assertArrayNotHasKey('canManageGuest', $this->body());
    }

    public function testGuestLinkAfterExclusionKeepsEuroPaymentAndDeletedExpensePermissions(): void
    {
        [$owner, $peer, , $candidate] = $this->users;
        $guest = $this->addGuest();
        $input = array_replace($this->command(), [
            'participantIds' => [$peer, $guest], 'currency' => 'RSD', 'manualRate' => '120', 'totalAmount' => 150000,
            'split' => ['method' => 'exact', 'values' => [$owner => 0, $guest => 120000, $peer => 30000]],
        ]);
        $removed = $this->saveGroupExpense($input);
        $this->request('DELETE', '/api/v1/debts/'.$removed, 0, etag: '"1"');
        self::assertResponseIsSuccessful();

        $id = $this->saveGroupExpense($input);
        $member = array_values(array_filter($this->body()['participants'], static fn (array $p): bool => $p['user']['id'] === $guest))[0];
        $this->request('POST', '/api/v1/connects/'.$member['connectId'].'/transfers', 0, [
            'senderId' => $guest, 'receiverId' => $owner, 'amount' => 500, 'currency' => 'EUR',
            'manualRate' => '120', 'relatedTransferId' => $member['transferId'],
        ], Uuid::v4()->toRfc4122());
        self::assertResponseStatusCodeSame(201);
        $payment = $this->body()['id'];
        unset($input['payerId'], $input['split']['values'][$guest]);
        $input['participantIds'] = [$peer];
        $input['split']['values'][$owner] = 120000;
        $this->request('PUT', '/api/v1/debts/'.$id, 0, $input, etag: '"1"');
        self::assertResponseIsSuccessful();
        $this->linkGuestToAccount($guest, 3);
        $this->request('GET', '/api/v1/debts/'.$id, 3);
        self::assertResponseStatusCodeSame(404);
        $this->request('GET', '/api/v1/debts/'.$removed, 3);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->body()['isDeleted']);
        self::assertFalse($this->body()['canEdit']);
        $this->request('GET', '/api/v1/transfers/'.$payment, 3);
        self::assertResponseIsSuccessful();
        $manual = $this->body();
        self::assertSame($member['connectId'], $manual['connectId']);
        self::assertSame($member['transferId'], $manual['relatedTransferId']);
        self::assertSame($candidate, $manual['sender']['id']);
        self::assertSame($owner, $manual['createdBy']['id']);
        self::assertSame('EUR', $manual['currency']);
        self::assertSame('120', $manual['settlementRate']);
        self::assertSame(500, $manual['amount']);
        self::assertNull($manual['excessAmount']);
        self::assertNull($manual['debtReference']);
        $this->request('GET', '/api/v1/transfers/'.$member['transferId'], 3);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->body()['isDeleted']);
        self::assertSame(['id' => $id, 'isAccessible' => false], $this->body()['debtReference']);
    }

    public function testDebtPeopleSearchRespectsConnectionsAndCoParticipantPrivacy(): void
    {
        $debt = $this->create();
        $this->request('GET', '/api/v1/debt-people?q='.rawurlencode($this->users[2].'@example.test'), 0);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->users[2].'@example.test', $this->body()['items'][0]['email']);
        $this->request('GET', '/api/v1/debt-people?q='.rawurlencode($this->users[2].'@example.test'), 1);
        self::assertSame($this->users[2].'@example.test', $this->body()['items'][0]['email']);
        $this->request('GET', '/api/v1/debt-people?q=Financial%20person%202', 1);
        self::assertCount(1, $this->body()['items']);
        self::assertSame($this->users[2], $this->body()['items'][0]['id']);
        self::assertSame($this->users[2].'@example.test', $this->body()['items'][0]['email']);
        $this->request('GET', '/api/v1/debt-people?q=Financial%20person%203', 0);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/debt-people?ids='.implode(',', [$this->users[0], $this->users[2], $this->users[3]]), 0);
        self::assertResponseStatusCodeSame(200);
        self::assertSame([$this->users[0], $this->users[2]], array_column($this->body()['items'], 'id'));
        self::assertSame([null, $this->users[2].'@example.test'], array_column($this->body()['items'], 'email'));
        self::assertSame(['nextCursor' => null, 'hasMore' => false], $this->body()['pagination']);
        $this->request('GET', '/api/v1/debt-people?q=%25', 0);
        self::assertSame([], $this->body()['items']);
        $this->db->update('app_user', ['is_active' => 0], ['id' => $this->users[2]]);
        $this->request('GET', '/api/v1/debt-people?q=Financial%20person%202', 0);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/debt-people?q=Financial%20person%202&debtId='.$debt['id'], 0);
        self::assertResponseStatusCodeSame(200);
        self::assertFalse($this->body()['items'][0]['isActive']);
        $this->request('GET', '/api/v1/debt-people?ids='.$this->users[2].'&debtId='.$debt['id'], 0);
        self::assertResponseStatusCodeSame(200);
        self::assertSame($this->users[2], $this->body()['items'][0]['id']);
        self::assertFalse($this->body()['items'][0]['isActive']);
        $this->request('GET', '/api/v1/debt-people?ids='.$this->users[2].'&debtId='.$debt['id'], 1);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debt-people?ids=invalid', 0);
        $this->failure(400, 'INVALID_REQUEST');
        $this->request('GET', '/api/v1/debt-people?debtId='.$debt['id'], 1);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debt-people?viewerId='.$this->users[1], 0);
        $this->failure(400, 'INVALID_REQUEST');
        $this->request('GET', '/api/v1/debt-people', null);
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
    }

    public function testDebtPeopleSearchPagesAndBindsCursorToQueryAndViewer(): void
    {
        for ($n = 0; $n < 8; ++$n) {
            $id = Uuid::v4()->toRfc4122();
            $this->db->insert('app_user', ['id' => $id, 'name' => 'Page person '.$n, 'email' => $id.'@example.test', 'password_hash' => 'test-only', 'is_active' => 1, 'created_at' => '2026-10-01 00:00:00+00']);
            $pair = [$this->users[0], $id];
            sort($pair);
            $this->db->insert('connect', ['id' => Uuid::v4()->toRfc4122(), 'first_user_id' => $pair[0], 'second_user_id' => $pair[1], 'created_at' => '2026-10-01 00:00:00+00']);
        }
        $this->request('GET', '/api/v1/debt-people?q=Page', 0);
        self::assertResponseStatusCodeSame(200);
        $first = $this->body();
        self::assertCount(5, $first['items']);
        self::assertTrue($first['pagination']['hasMore']);
        $cursor = $first['pagination']['nextCursor'];
        $this->request('GET', '/api/v1/debt-people?q=Page&cursor='.rawurlencode($cursor), 0);
        self::assertResponseStatusCodeSame(200);
        $second = $this->body();
        self::assertCount(3, $second['items']);
        self::assertFalse($second['pagination']['hasMore']);
        self::assertCount(8, array_unique(array_column([...$first['items'], ...$second['items']], 'id')));
        $this->request('GET', '/api/v1/debt-people?q=other&cursor='.rawurlencode($cursor), 0);
        $this->failure(400, 'INVALID_REQUEST');
        $this->request('GET', '/api/v1/debt-people?q=Page&cursor='.rawurlencode($cursor), 1);
        $this->failure(400, 'INVALID_REQUEST');
    }

    public function testDebtPeopleSearchTreatsWildcardsLiterallyAndValidatesParameters(): void
    {
        $this->db->update('app_user', ['name' => 'A_1% Person'], ['id' => $this->users[1]]);
        foreach (['_', '%', 'A_1%'] as $query) {
            $this->request('GET', '/api/v1/debt-people?q='.rawurlencode($query), 0);
            self::assertResponseStatusCodeSame(200);
            self::assertSame([$this->users[1]], array_column($this->body()['items'], 'id'));
        }
        $this->request('GET', '/api/v1/debt-people?q='.rawurlencode(str_repeat('я', 100)), 0);
        self::assertResponseStatusCodeSame(200);
        $this->request('GET', '/api/v1/debt-people?q='.rawurlencode(str_repeat('я', 101)), 0);
        $this->failure(400, 'INVALID_REQUEST');
        foreach (['cursor=%21', 'cursor='.str_repeat('a', 1025), 'q%5B%5D=x', 'debtId=not-a-uuid'] as $query) {
            $this->request('GET', '/api/v1/debt-people?'.$query, 0);
            self::assertResponseStatusCodeSame('debtId=not-a-uuid' === $query ? 404 : 400);
            self::assertSame('debtId=not-a-uuid' === $query ? 'DEBT_NOT_AVAILABLE' : 'INVALID_REQUEST', $this->body()['error']['code']);
        }
    }

    public function testDebtPeopleSearchDoesNotRepeatIdenticallyNamedPeopleAcrossPages(): void
    {
        for ($n = 0; $n < 7; ++$n) {
            $id = Uuid::v4()->toRfc4122();
            $this->db->insert('app_user', ['id' => $id, 'name' => 'Same name', 'email' => $id.'@example.test', 'password_hash' => 'test-only', 'is_active' => 1, 'created_at' => '2026-10-01 00:00:00+00']);
            $pair = [$this->users[0], $id];
            sort($pair);
            $this->db->insert('connect', ['id' => Uuid::v4()->toRfc4122(), 'first_user_id' => $pair[0], 'second_user_id' => $pair[1], 'created_at' => '2026-10-01 00:00:00+00']);
        }
        $this->request('GET', '/api/v1/debt-people?q=same%20name', 0);
        self::assertResponseStatusCodeSame(200);
        $first = $this->body();
        self::assertCount(5, $first['items']);
        $this->request('GET', '/api/v1/debt-people?q=same%20name&cursor='.rawurlencode($first['pagination']['nextCursor']), 0);
        self::assertResponseStatusCodeSame(200);
        $second = $this->body();
        self::assertCount(2, $second['items']);
        self::assertFalse($second['pagination']['hasMore']);
        self::assertCount(7, array_unique(array_column([...$first['items'], ...$second['items']], 'id')));
    }

    public function testBalanceSummaryNetsEachPairBeforeSummingAndIncludesInactiveCounterparties(): void
    {
        $this->create(); // Two automatic shares of 334 cents, both owed to viewer 0.
        $this->manual($this->users[1], $this->users[0], 634); // Overpayment: viewer now owes 300 to user 1.
        $this->manual($this->users[2], $this->users[3], 999); // Foreign pair must not affect viewer 0.
        $this->manual($this->users[0], $this->users[1], 100000, true);
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[2]]);
        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 300, 'totalReceivableAmount' => 334], $this->body());
        $this->assertNoForeignEmails($this->body(), 0);
        $this->request('GET', '/api/v1/transfers/balance-summary', 1);
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 0, 'totalReceivableAmount' => 300], $this->body());
        $this->manual($this->users[0], $this->users[1], 300); // Exactly settled pair contributes neither side.
        $this->db->executeStatement('UPDATE transfer SET is_deleted=true WHERE receiver_id=? AND type=?', [$this->users[2], 'DEBT_SHARE']);
        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 0, 'totalReceivableAmount' => 0], $this->body());
    }

    public function testBalanceSummaryKeepsOppositeConnectionsSeparate(): void
    {
        $this->manual($this->users[2], $this->users[0], 1000);
        $this->manual($this->users[0], $this->users[1], 700);

        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 1000, 'totalReceivableAmount' => 700], $this->body());
    }

    public function testBalanceSummaryIncludesEveryConnectionAndUsesWideIntegerTotals(): void
    {
        for ($n = 0; $n < 25; ++$n) {
            $id = Uuid::v4()->toRfc4122();
            $this->db->insert('app_user', ['id' => $id, 'name' => 'Counterparty', 'email' => $id.'@example.test', 'password_hash' => 'test-only', 'is_active' => 1, 'created_at' => '2026-10-01 00:00:00+00']);
            $this->manual($this->users[0], $id, 2147483647);
        }
        $this->request('GET', '/api/v1/transfers/balance-summary');
        self::assertResponseStatusCodeSame(200);
        self::assertSame(['currency' => 'EUR', 'totalOwedAmount' => 0, 'totalReceivableAmount' => 25 * 2147483647], $this->body());
    }

    public function testHomeExpenseLimitOrdersByCreationAndIncludesPayerOutsideSplit(): void
    {
        $ids = [];
        for ($n = 0; $n < 7; ++$n) {
            $command = [...$this->command(), 'title' => 'Expense '.$n, 'includePayerInSplit' => false];
            $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
            self::assertResponseStatusCodeSame(201);
            $ids[] = $this->body()['id'];
        }
        // Same timestamps exercise the stable id tie breaker; edits never affect order.
        $this->db->executeStatement('UPDATE debt SET created_at=?,version=2', ['2026-10-18 10:00:00+00']);
        rsort($ids);
        $this->db->executeStatement('UPDATE debt SET is_deleted=true WHERE id=?', [$ids[0]]);
        foreach ([0, 1] as $viewer) {
            $this->request('GET', '/api/v1/debts?limit=5&status=active', $viewer);
            self::assertResponseStatusCodeSame(200);
            self::assertSame(array_slice($ids, 1, 5), array_column($this->body()['items'], 'id'));
        }
        $this->db->executeStatement('UPDATE debt_participant SET is_deleted=true WHERE user_id=?', [$this->users[1]]);
        foreach ([1, 3] as $viewer) {
            $this->request('GET', '/api/v1/debts?limit=5&status=active', $viewer);
            self::assertSame([], $this->body()['items']);
        }
    }

    public function testUserTransferHistoryFiltersDirectionPaginatesAndHidesForeignOperations(): void
    {
        $this->manual($this->users[1], $this->users[0], 100);
        $this->manual($this->users[2], $this->users[0], 200, true);
        $this->manual($this->users[0], $this->users[1], 300);
        $this->manual($this->users[2], $this->users[3], 999);

        $this->request('GET', '/api/v1/transfers?direction=incoming&limit=1');
        self::assertResponseStatusCodeSame(200);
        self::assertTrue($this->client->getResponse()->headers->hasCacheControlDirective('no-store'));
        $first = $this->body();
        self::assertCount(1, $first['items']);
        self::assertTrue($first['pagination']['hasMore']);
        $this->request('GET', '/api/v1/transfers?direction=incoming&limit=1&cursor='.$first['pagination']['nextCursor']);
        $second = $this->body();
        self::assertCount(1, $second['items']);
        self::assertFalse($second['pagination']['hasMore']);
        self::assertNotSame($first['items'][0]['id'], $second['items'][0]['id']);
        $incoming = [$first['items'][0], $second['items'][0]];
        $amounts = array_column($incoming, 'amount');
        sort($amounts);
        self::assertSame([100, 200], $amounts);
        self::assertCount(1, array_filter($incoming, fn (array $item): bool => $item['isDeleted']));
        $this->assertNoForeignEmails($this->body(), 0);
        $this->request('GET', '/api/v1/transfers?direction=outgoing');
        self::assertSame([300], array_column($this->body()['items'], 'amount'));
        foreach (['', '?direction=invalid', '?direction=incoming&limit=101', '?direction=incoming&viewerId='.$this->users[1], '?direction=incoming&cursor=invalid'] as $query) {
            $this->request('GET', '/api/v1/transfers'.$query);
            $this->failure(400, 'INVALID_REQUEST');
        }
        $this->request('GET', '/api/v1/transfers?direction=incoming', null);
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
    }

    private function manual(string $sender, string $receiver, int $amount, bool $deleted = false): void
    {
        $pair = [$sender, $receiver];
        sort($pair);
        $connect = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id=? AND second_user_id=?', $pair);
        if (false === $connect) {
            $connect = Uuid::v4()->toRfc4122();
            $this->db->insert('connect', ['id' => $connect, 'first_user_id' => $pair[0], 'second_user_id' => $pair[1], 'created_at' => '2026-10-18 00:00:00+00']);
        }
        $this->db->insert('transfer', ['id' => Uuid::v4()->toRfc4122(), 'connect_id' => $connect, 'sender_id' => $sender, 'receiver_id' => $receiver, 'amount' => $amount, 'type' => 'MANUAL', 'created_by_id' => $sender, 'created_at' => '2026-10-18 00:00:00+00', 'is_deleted' => $deleted, 'version' => 1], ['is_deleted' => 'boolean']);
    }

    public function testCreateReplayReadAndPerspectiveBalances(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $command = $this->command();
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $debt = $this->body();
        self::assertResponseHeaderSame('ETag', '"1"');
        self::assertResponseHeaderSame('Location', '/api/v1/debts/'.$debt['id']);
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        self::assertEquals($debt, $this->body());
        $command['totalAmount'] = 2000;
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        $this->failure(409, 'IDEMPOTENCY_KEY_REUSED');
        $participant = array_values(array_filter($debt['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[1]))[0];
        $this->request('GET', '/api/v1/transfers/'.$participant['transferId'], 1);
        self::assertResponseStatusCodeSame(200);
        self::assertResponseHeaderSame('ETag', '"1"');
        $transfer = $this->body();
        self::assertSame(334, $transfer['amount']);
        self::assertFalse($transfer['canEdit']);
        self::assertFalse($transfer['canDelete']);
        self::assertNull($transfer['createdBy']);
        self::assertTrue($transfer['debtReference']['isAccessible']);
        foreach ([0 => 334, 1 => -334] as $viewer => $expected) {
            $this->request('GET', '/api/v1/connects/'.$transfer['connectId'], $viewer);
            self::assertSame($expected, $this->body()['balanceAmount']);
            $this->request('GET', '/api/v1/connects', $viewer);
            $rows = array_column($this->body()['items'], null, 'id');
            self::assertSame($expected, $rows[$transfer['connectId']]['balanceAmount']);
            $this->request('GET', '/api/v1/connects/'.$transfer['connectId'].'/transfers', $viewer);
            self::assertSame($transfer['id'], $this->body()['items'][0]['id']);
        }
        $connect01 = (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id IN (?,?) AND second_user_id IN (?,?)', [$this->users[0], $this->users[1], $this->users[0], $this->users[1]]);
        $connect02 = (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id IN (?,?) AND second_user_id IN (?,?)', [$this->users[0], $this->users[2], $this->users[0], $this->users[2]]);
        $connect12 = (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id IN (?,?) AND second_user_id IN (?,?)', [$this->users[1], $this->users[2], $this->users[1], $this->users[2]]);
        foreach ([0, 1, 2] as $viewer) {
            $this->request('GET', '/api/v1/debts/'.$debt['id'], $viewer);
            self::assertResponseStatusCodeSame(200);
            $detail = $this->body();
            self::assertSame(0 === $viewer, $detail['canEdit']);
            $participants = [];
            foreach ($detail['participants'] as $participant) {
                $participants[$participant['user']['id']] = $participant;
            }
            $expectedConnects = match ($viewer) {
                0 => [$this->users[0] => null, $this->users[1] => $connect01, $this->users[2] => $connect02],
                1 => [$this->users[0] => $connect01, $this->users[1] => null, $this->users[2] => $connect12],
                2 => [$this->users[0] => $connect02, $this->users[1] => $connect12, $this->users[2] => null],
            };
            self::assertEquals($expectedConnects, array_map(static fn (array $participant): ?string => $participant['connectId'], $participants));
            $this->request('GET', '/api/v1/debts', $viewer);
            self::assertSame($debt['id'], $this->body()['items'][0]['id']);
            self::assertSame(3, $this->body()['items'][0]['participantCount']);
        }
        $this->request('GET', '/api/v1/debts', 3);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 3);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $hiddenDebtError = $this->body()['error'];
        $this->request('GET', '/api/v1/debts/'.Uuid::v4()->toRfc4122(), 3);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        self::assertSame($hiddenDebtError['code'], $this->body()['error']['code']);
        self::assertSame($hiddenDebtError['message'], $this->body()['error']['message']);
        $this->request('GET', '/api/v1/transfers/'.$transfer['id'], 2);
        $this->failure(404, 'TRANSFER_NOT_AVAILABLE');
        $hiddenTransferError = $this->body()['error'];
        $this->request('GET', '/api/v1/transfers/'.Uuid::v4()->toRfc4122(), 2);
        $this->failure(404, 'TRANSFER_NOT_AVAILABLE');
        self::assertSame($hiddenTransferError['code'], $this->body()['error']['code']);
        self::assertSame($hiddenTransferError['message'], $this->body()['error']['message']);
        $this->request('GET', '/api/v1/connects/'.$transfer['connectId'].'/transfers', 3);
        $this->failure(404, 'RESOURCE_NOT_FOUND');
        $hiddenHistoryError = $this->body()['error'];
        $this->request('GET', '/api/v1/connects/'.Uuid::v4()->toRfc4122().'/transfers', 3);
        $this->failure(404, 'RESOURCE_NOT_FOUND');
        self::assertSame($hiddenHistoryError['code'], $this->body()['error']['code']);
        self::assertSame($hiddenHistoryError['message'], $this->body()['error']['message']);
        self::assertStringNotContainsString('Dinner', (string) $this->client->getResponse()->getContent());
        self::assertStringNotContainsString('@example.test', json_encode($debt, JSON_THROW_ON_ERROR));
    }

    public function testIdempotencyKeyIsScopedByUserAndOperation(): void
    {
        $key = Uuid::v4()->toRfc4122();
        $command = $this->command();

        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $firstDebt = $this->body();

        // The same key and operation are independent in another user's scope.
        $this->request('POST', '/api/v1/debts', 1, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $otherUserDebt = $this->body();
        self::assertNotSame($firstDebt['id'], $otherUserDebt['id']);

        // The same key in the same user scope is also independent for a new operation.
        $connect = (string) $this->db->fetchOne(
            'SELECT id FROM connect WHERE (first_user_id=? AND second_user_id=?) OR (first_user_id=? AND second_user_id=?)',
            [$this->users[0], $this->users[1], $this->users[1], $this->users[0]],
        );
        $this->request('POST', '/api/v1/connects/'.$connect.'/transfers', 0, [
            'senderId' => $this->users[1],
            'receiverId' => $this->users[0],
            'amount' => 100,
        ], $key);
        self::assertResponseStatusCodeSame(201);
        $manualTransfer = $this->body();

        // Replaying the original operation still returns its own saved result.
        $this->request('POST', '/api/v1/debts', 0, $command, $key);
        self::assertResponseStatusCodeSame(201);
        $replayedDebt = $this->body();
        self::assertEquals($firstDebt, $replayedDebt);
        self::assertSame($firstDebt['id'], $replayedDebt['id']);
        self::assertSame(3, (int) $this->db->fetchOne('SELECT COUNT(*) FROM idempotency_record WHERE idempotency_key=?', [$key]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt'));
        self::assertSame($this->users[0], $manualTransfer['createdBy']['id']);
    }

    public function testForeignEmailsAreAbsentFromEveryNestedFinancialReadModel(): void
    {
        $debt = $this->create();
        $participant = array_values(array_filter($debt['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[1]))[0];
        $transferId = $participant['transferId'];
        $transferConnectId = (string) $this->db->fetchOne('SELECT connect_id FROM transfer WHERE id=?', [$transferId]);

        // Debt creation also returns the full nested debt representation.
        $this->assertNoForeignEmails($debt, 0);

        foreach ([0, 1, 2] as $viewer) {
            $this->request('GET', '/api/v1/connects', $viewer);
            self::assertResponseStatusCodeSame(200);
            $this->assertNoForeignEmails($this->body(), $viewer);

            $connectIds = $this->db->fetchFirstColumn(
                'SELECT id FROM connect WHERE first_user_id=? OR second_user_id=?',
                [$this->users[$viewer], $this->users[$viewer]],
            );
            foreach ($connectIds as $connectId) {
                $this->request('GET', '/api/v1/connects/'.$connectId, $viewer);
                self::assertResponseStatusCodeSame(200);
                $this->assertNoForeignEmails($this->body(), $viewer);
            }

            $this->request('GET', '/api/v1/debts', $viewer);
            self::assertResponseStatusCodeSame(200);
            $this->assertNoForeignEmails($this->body(), $viewer);

            $this->request('GET', '/api/v1/debts/'.$debt['id'], $viewer);
            self::assertResponseStatusCodeSame(200);
            $this->assertNoForeignEmails($this->body(), $viewer);
        }

        foreach ([0, 1] as $viewer) {
            $this->request('GET', '/api/v1/transfers/'.$transferId, $viewer);
            self::assertResponseStatusCodeSame(200);
            $this->assertNoForeignEmails($this->body(), $viewer);

            $this->request('GET', '/api/v1/connects/'.$transferConnectId.'/transfers', $viewer);
            self::assertResponseStatusCodeSame(200);
            $this->assertNoForeignEmails($this->body(), $viewer);
        }
    }

    public function testDebtCreationRejectsInactivePayerOrParticipantWithoutPartialWrites(): void
    {
        /** @var array<string, array{int, array{payerId: string, participantIds: list<string>}}> $cases */
        $cases = [
            'payer' => [1, ['payerId' => $this->users[1], 'participantIds' => [$this->users[0], $this->users[2]]]],
            'participant' => [2, ['payerId' => $this->users[0], 'participantIds' => [$this->users[1], $this->users[2]]]],
        ];
        foreach ($cases as $role => [$inactiveUser, $overrides]) {
            $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[$inactiveUser]]);
            $command = [...$this->command(), ...$overrides];
            $before = [
                'debts' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt'),
                'participants' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt_participant'),
                'transfers' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer'),
                'connects' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM connect'),
            ];
            $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
            $this->failure(409, 'INACTIVE_USER');
            self::assertSame($before, [
                'debts' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt'),
                'participants' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt_participant'),
                'transfers' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer'),
                'connects' => (int) $this->db->fetchOne('SELECT COUNT(*) FROM connect'),
            ], 'Rejected '.$role.' inactivity must leave no financial rows behind.');
            $this->db->executeStatement('UPDATE app_user SET is_active=true WHERE id=?', [$this->users[$inactiveUser]]);
        }
    }

    public function testInactiveBearerCannotIssueAnyImplementedProtectedCommand(): void
    {
        $debt = $this->create();
        $transfer = $debt['participants'][1]['transferId'];
        $connect = (string) $this->db->fetchOne('SELECT connect_id FROM transfer WHERE id=?', [$transfer]);
        $this->request('POST', '/api/v1/connect-invitations', 0);
        self::assertResponseStatusCodeSame(200);
        $invitationToken = $this->body()['token'];
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[0]]);

        /** @var list<array{string, string, ?array<string, mixed>, ?string, ?string}> $commands */
        $commands = [
            ['GET', '/api/v1/transfers/balance-summary', null, null, null],
            ['POST', '/api/v1/auth/logout-all', null, null, null],
            ['POST', '/api/v1/account/password-change', ['currentPassword' => 'test-only', 'newPassword' => 'New secure password 123!'], null, null],
            ['POST', '/api/v1/connect-invitations', null, null, null],
            ['POST', '/api/v1/connect-invitations/'.$invitationToken.'/accept', null, null, null],
            ['POST', '/api/v1/debts', $this->command(), Uuid::v4()->toRfc4122(), null],
            ['PUT', '/api/v1/debts/'.$debt['id'], $this->command(), null, '"1"'],
            ['POST', '/api/v1/connects/'.$connect.'/transfers', ['senderId' => $this->users[0], 'receiverId' => $this->users[1], 'amount' => 100], Uuid::v4()->toRfc4122(), null],
        ];

        foreach ($commands as [$method, $path, $body, $key, $etag]) {
            $this->request($method, $path, 0, $body, $key, $etag);
            $this->failure(401, 'AUTHENTICATION_REQUIRED');
        }

        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT COUNT(*) FROM connect_invitation WHERE created_by_id=? AND used_at IS NULL', [$this->users[0]]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer'));
        self::assertSame('Financial person 0', $this->db->fetchOne('SELECT name FROM app_user WHERE id=?', [$this->users[0]]));
    }

    public function testExcludedParticipantRetainsTransferWithoutLeakingDebtAndDeletionFreezesAccess(): void
    {
        $debt = $this->create();
        $p = array_values(array_filter($debt['participants'], fn (array $p): bool => $p['user']['id'] === $this->users[1]))[0];
        $this->db->executeStatement('UPDATE debt_participant SET is_deleted=true WHERE id=?', [$p['debtParticipantId']]);
        $this->db->executeStatement('UPDATE transfer SET is_deleted=true,version=2 WHERE id=?', [$p['transferId']]);
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 1);
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debts', 1);
        self::assertSame([], $this->body()['items']);
        $this->request('GET', '/api/v1/transfers/'.$p['transferId'], 1);
        self::assertResponseStatusCodeSame(200);
        $t = $this->body();
        self::assertSame(['id' => $debt['id'], 'isAccessible' => false], $t['debtReference']);
        self::assertTrue($t['isDeleted']);
        self::assertResponseHeaderSame('ETag', '"2"');
        $this->request('GET', '/api/v1/connects/'.$t['connectId'], 1);
        self::assertSame(0, $this->body()['balanceAmount']);
        $this->request('GET', '/api/v1/connects/'.$t['connectId'].'/transfers', 1);
        self::assertTrue($this->body()['items'][0]['isDeleted']);
        $this->db->executeStatement('UPDATE debt SET is_deleted=true,version=2 WHERE id=?', [$debt['id']]);
        $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$this->users[0]]);
        $this->request('GET', '/api/v1/debts', 2);
        self::assertSame($debt['id'], $this->body()['items'][0]['id']);
        self::assertTrue($this->body()['items'][0]['isDeleted']);
        $this->request('GET', '/api/v1/debts/'.$debt['id'], 2);
        self::assertResponseStatusCodeSame(200);
        $body = $this->body();
        self::assertTrue($body['isDeleted']);
        self::assertFalse($body['canEdit']);
        self::assertFalse($body['payer']['isActive']);
        self::assertSame(2, $body['participantCount']);
    }

    public function testExactWideBalanceIgnoresDeletedAndDependsOnlyOnLedger(): void
    {
        $pair = [$this->users[0], $this->users[1]];
        sort($pair);
        $connect = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id=? AND second_user_id=?', $pair);
        self::assertIsString($connect);
        $rows = [[0, 1, 2147483647, 0], [0, 1, 2147483647, 0], [1, 0, 99, 0], [0, 1, 700, 1]];
        foreach (array_reverse($rows) as [$s,$r,$amount,$deleted]) {
            $this->db->insert('transfer', ['id' => Uuid::v4()->toRfc4122(), 'connect_id' => $connect, 'sender_id' => $this->users[$s], 'receiver_id' => $this->users[$r], 'amount' => $amount, 'type' => 'MANUAL', 'created_by_id' => $this->users[$s], 'created_at' => '2026-10-01 00:00:00+00', 'is_deleted' => $deleted, 'version' => 1]);
        }
        foreach ([0 => 4294967195, 1 => -4294967195] as $viewer => $expected) {
            $this->request('GET', '/api/v1/connects/'.$connect, $viewer);
            self::assertSame($expected, $this->body()['balanceAmount']);
            $this->request('GET', '/api/v1/connects/'.$connect.'/transfers', $viewer);
            self::assertCount(4, $this->body()['items']);
        }
    }

    public function testKeysetPagesDoNotRepeatTiedDates(): void
    {
        $created = [];
        for ($n = 0; $n < 5; ++$n) {
            $created[] = $this->create()['id'];
        }
        $this->db->executeStatement("UPDATE debt SET created_at='2026-10-01 00:00:00+00' WHERE created_by_id=?", [$this->users[0]]);
        $seen = [];
        $cursor = null;
        do {
            $this->request('GET', '/api/v1/debts?limit=2'.(null === $cursor ? '' : '&cursor='.$cursor));
            $page = $this->body();
            $seen = array_merge($seen, array_column($page['items'], 'id'));
            $cursor = $page['pagination']['nextCursor'];
            self::assertSame(null !== $cursor, $page['pagination']['hasMore']);
        } while (null !== $cursor);
        rsort($created);
        self::assertSame($created, $seen);
        $connect = $this->db->fetchOne('SELECT connect_id FROM transfer WHERE receiver_id=? LIMIT 1', [$this->users[1]]);
        self::assertIsString($connect);
        $this->db->executeStatement("UPDATE transfer SET created_at='2026-10-01 00:00:00+00' WHERE connect_id=?", [$connect]);
        $seen = [];
        $cursor = null;
        do {
            $this->request('GET', '/api/v1/connects/'.$connect.'/transfers?limit=2'.(null === $cursor ? '' : '&cursor='.$cursor), 1);
            $page = $this->body();
            $seen = array_merge($seen, array_column($page['items'], 'id'));
            $cursor = $page['pagination']['nextCursor'];
        } while (null !== $cursor);
        self::assertCount(5, array_unique($seen));
        $expected = $this->db->fetchFirstColumn('SELECT id FROM transfer WHERE connect_id=? ORDER BY created_at DESC,id DESC', [$connect]);
        self::assertSame($expected, $seen);
    }

    #[DataProvider('invalidCommands')]
    public function testInvalidWireTypesAndValuesDoNotWrite(string $field, mixed $value): void
    {
        $command = $this->command();
        $command[$field] = $value;
        $this->request('POST', '/api/v1/debts', 0, $command, Uuid::v4()->toRfc4122());
        $this->failure(422, 'VALIDATION_ERROR');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt WHERE created_by_id=?', [$this->users[0]]));
    }

    /** @return iterable<string,array{string,mixed}> */
    public static function invalidCommands(): iterable
    {
        yield 'zero' => ['totalAmount', 0];
        yield 'overflow' => ['totalAmount', 2147483648];
        yield 'float' => ['totalAmount', 10.5];
        yield 'numeric string' => ['totalAmount', '1001'];
        yield 'bool' => ['includePayerInSplit', 'true'];
        yield 'empty' => ['participantIds', []];
        yield 'wrong member' => ['participantIds', [7]];
        yield 'title' => ['title', '  '];
    }

    public function testGeneratedLedgerPermutationsPreserveBalanceAndSign(): void
    {
        $pair = [$this->users[0], $this->users[1]];
        sort($pair);
        $connect = $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id=? AND second_user_id=?', $pair);
        self::assertIsString($connect);
        $entries = [];
        $expected = 0;
        for ($n = 1; $n <= 32; ++$n) {
            $sender = $n % 2;
            $amount = ($n * 7919) % 100000 + 1;
            $deleted = 0 === $n % 5;
            $entries[] = ['id' => Uuid::v4()->toRfc4122(), 'connect_id' => $connect, 'sender_id' => $this->users[$sender], 'receiver_id' => $this->users[1 - $sender], 'amount' => $amount, 'type' => 'MANUAL', 'created_by_id' => $this->users[$sender], 'created_at' => '2026-10-01 00:00:00+00', 'is_deleted' => $deleted, 'version' => 1];
            if (!$deleted) {
                $expected += 0 === $sender ? $amount : -$amount;
            }
        }
        $alternate = [...array_slice($entries, 16), ...array_slice($entries, 0, 16)];
        foreach ([$entries, array_reverse($entries), $alternate] as $permutation) {
            $this->db->executeStatement('DELETE FROM transfer WHERE connect_id=?', [$connect]);
            foreach ($permutation as $entry) {
                $this->db->insert('transfer', $entry, ['is_deleted' => 'boolean']);
            }
            foreach ([0 => $expected, 1 => -$expected] as $viewer => $balance) {
                $this->request('GET', '/api/v1/connects/'.$connect, $viewer);
                self::assertResponseStatusCodeSame(200);
                self::assertSame($balance, $this->body()['balanceAmount']);
            }
        }
    }

    public function testRequiredHeadersProtectedPathsAndInvalidPagination(): void
    {
        foreach (['/api/v1/debts', '/api/v1/debts/invalid', '/api/v1/transfers/invalid', '/api/v1/connects/invalid/transfers'] as $path) {
            $this->request('GET', $path, null);
            $this->failure(401, 'AUTHENTICATION_REQUIRED');
        }
        $this->request('POST', '/api/v1/debts', null, $this->command(), Uuid::v4()->toRfc4122());
        $this->failure(401, 'AUTHENTICATION_REQUIRED');
        self::assertSame(0, (int) $this->db->fetchOne('SELECT COUNT(*) FROM debt'));

        $this->request('POST', '/api/v1/debts', 0, $this->command());
        $this->failure(400, 'IDEMPOTENCY_KEY_REQUIRED');
        foreach (['limit=0', 'limit=101', 'limit[]=20', 'cursor=invalid', 'cursor[]=bad', 'otherUserId=foo'] as $q) {
            $this->request('GET', '/api/v1/debts?'.$q);
            $this->failure(400, 'INVALID_REQUEST');
        }
        $this->request('GET', '/api/v1/transfers/invalid');
        $this->failure(404, 'TRANSFER_NOT_AVAILABLE');
        $this->request('GET', '/api/v1/debts/invalid');
        $this->failure(404, 'DEBT_NOT_AVAILABLE');
    }
}
