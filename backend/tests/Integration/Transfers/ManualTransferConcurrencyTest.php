<?php

declare(strict_types=1);

namespace App\Tests\Integration\Transfers;

use App\Debts\Application\CreateDebtCommand;
use App\Debts\Application\UpdateDebtCommand;
use App\Tests\Fixture\Concurrency\ManualTransferCommandRunner;
use App\Transfers\Application\CreateManualTransferCommand;
use App\Transfers\Application\UpdateManualTransferCommand;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Uid\Uuid;

final class ManualTransferConcurrencyTest extends KernelTestCase
{
    private Connection $db;
    /** @var list<string> */ private array $users = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        for ($n = 0; $n < 3; ++$n) {
            $id = Uuid::v4()->toRfc4122();
            $this->users[] = $id;
            $this->db->insert('app_user', ['id' => $id, 'name' => 'Concurrent finance', 'email' => $id.'@example.test', 'password_hash' => 'test-only', 'is_active' => true, 'created_at' => '2026-10-11 12:00:00+00'], ['is_active' => 'boolean']);
        }
        foreach ([$this->users[1], $this->users[2]] as $other) {
            $pair = [$this->users[0], $other];
            sort($pair);
            $this->db->insert('connect', ['id' => Uuid::v4()->toRfc4122(), 'first_user_id' => $pair[0], 'second_user_id' => $pair[1], 'created_at' => '2026-10-11 12:00:00+00']);
        }
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        foreach (['transfer' => 'sender_id', 'debt_participant' => 'user_id', 'debt_payers' => 'user_id', 'debt' => 'payer_id', 'idempotency_record' => 'user_id', 'connect' => 'first_user_id'] as $table => $column) {
            $this->db->executeStatement('DELETE FROM '.$table.' WHERE '.$column.' IN (?,?,?)', $this->users);
            if ('connect' === $table) {
                $this->db->executeStatement('DELETE FROM connect WHERE second_user_id IN (?,?,?)', $this->users);
            }
        }
        foreach ($this->users as $id) {
            $this->db->delete('app_user', ['id' => $id]);
        }
        parent::tearDown();
    }

    #[DataProvider('races')]
    public function testActualDatabaseLockProtectsManualCreation(string $race): void
    {
        $c = self::getContainer();
        self::assertInstanceOf(TestContainer::class, $c);
        [$a,$payer,$other] = $this->users;
        $first = ['author' => $a, 'connect' => (string) $this->db->fetchOne('SELECT id FROM connect WHERE (first_user_id=? AND second_user_id=?) OR (first_user_id=? AND second_user_id=?)', [$a, $other, $other, $a]), 'other' => $other, 'key' => Uuid::v4()->toRfc4122(), 'amount' => 1001];
        if ('linked' === $race) {
            $debt = $c->get('test.create_debt')->handle(new CreateDebtCommand('Concurrent settlement', null, 1500, $other, [$a], false, Uuid::v4()->toRfc4122()), $other)['body'];
            $first['share'] = $debt['participants'][0]['transferId'];
        }
        $second = $first;
        if (in_array($race, ['different key', 'linked'], true) || 'deactivation' === $race) {
            $second['key'] = Uuid::v4()->toRfc4122();
        }
        if ('changed body' === $race) {
            $second['amount'] = 2001;
        }
        $this->db->beginTransaction();
        $expected = ManualTransferCommandRunner::perform($c, $first);
        $process = proc_open([PHP_BINARY, '-r', 'require "tests/bootstrap.php"; \App\Tests\Fixture\Concurrency\ManualTransferCommandRunner::main();'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 12);
        try {
            $pid = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $pid);
            fwrite($pipes[0], json_encode($second, JSON_THROW_ON_ERROR)."\n");
            fflush($pipes[0]);
            $deadline = microtime(true) + 4;
            do {
                $blocked = (int) $this->db->fetchOne('SELECT cardinality(pg_blocking_pids(?))', [$pid]);
            } while (0 === $blocked && microtime(true) < $deadline);
            self::assertGreaterThan(0, $blocked, 'Contender must wait on a real PostgreSQL lock.');
            if ('deactivation' === $race) {
                $this->db->executeStatement('UPDATE app_user SET is_active=false WHERE id=?', [$other]);
            }
            if ('rollback' === $race) {
                $this->db->rollBack();
            } else {
                $this->db->commit();
            }
            $actual = trim((string) fgets($pipes[1]));
            if ('same' === $race) {
                self::assertSame($expected, $actual);
            } elseif ('changed body' === $race) {
                self::assertSame('IDEMPOTENCY_KEY_REUSED', $actual);
            } elseif ('deactivation' === $race) {
                self::assertSame('INACTIVE_USER', $actual);
            } else {
                self::assertTrue(Uuid::isValid($actual));
                self::assertNotSame($expected, $actual);
            }
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            } proc_terminate($process);
            proc_close($process);
        }
        if (isset($first['share'])) {
            self::assertSame(1500, (int) $this->db->fetchOne('SELECT SUM(credited_amount) FROM transfer WHERE related_transfer_id=?', [$first['share']]));
            self::assertSame(502, (int) $this->db->fetchOne('SELECT SUM(excess_amount) FROM transfer WHERE related_transfer_id=?', [$first['share']]));
        }
        $transfers = in_array($race, ['different key', 'linked'], true) ? 2 : 1;
        self::assertSame($transfers, (int) $this->db->fetchOne('SELECT COUNT(*) FROM transfer WHERE created_by_id=?', [$a]));
        self::assertSame($transfers, (int) $this->db->fetchOne('SELECT COUNT(*) FROM idempotency_record WHERE user_id=?', [$a]));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT COUNT(*) FROM connect WHERE first_user_id IN (?,?,?) OR second_user_id IN (?,?,?)', [...$this->users, ...$this->users]));
    }

    /** @return iterable<string,array{string}> */
    public static function races(): iterable
    {
        foreach (['same', 'changed body', 'different key', 'rollback', 'deactivation', 'linked'] as $race) {
            yield $race => [$race];
        }
    }

    public function testConcurrentCorrectionUsesTheNewContributionsUnderTheExpenseLock(): void
    {
        $container = self::getContainer();
        [$a, $b, $v] = $this->users;
        $key = static fn (): string => Uuid::v4()->toRfc4122();
        $payers = static fn (int $first): array => [['userId' => $a, 'amount' => $first], ['userId' => $b, 'amount' => 12000 - $first]];
        $expense = $container->get('test.create_debt')->handle(new CreateDebtCommand('Shared', null, 12000, '', $this->users, false, $key(), payers: $payers(7000)), $a)['body'];
        $pair = (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id=? AND second_user_id=?', [min($a, $v), max($a, $v)]);
        $payment = $container->get('test.create_manual_transfer')->handle(new CreateManualTransferCommand($pair, $v, $a, 3000, $key(), relatedDebtId: $expense['id']), $v)['body'];
        self::assertSame(3000, $payment['creditedAmount']);

        $this->db->beginTransaction();
        $container->get('test.update_debt')->handle(new UpdateDebtCommand($expense['id'], 'Shared', null, 12000, $this->users, false, 1, payers: $payers(6000)), $a);
        $this->assertBlockedUpdateResult(['author' => $v, 'transfer' => $payment['id'], 'sender' => $v, 'receiver' => $a, 'amount' => 3100, 'version' => 1], 'version:2');
        self::assertSame(['credited_amount' => 2000, 'excess_amount' => 1100], $this->db->fetchAssociative('SELECT credited_amount, excess_amount FROM transfer WHERE id=?', [$payment['id']]));
        self::assertSame(2000, (int) $this->db->fetchOne('SELECT SUM(amount-credited_amount) FROM transfer WHERE debt_id=? AND NOT is_deleted', [$expense['id']]));
    }

    public function testActualRowLockSerializesUpdateAndDeleteWriters(): void
    {
        $c = self::getContainer();
        self::assertInstanceOf(TestContainer::class, $c);
        [$author, $other] = $this->users;
        $connect = (string) $this->db->fetchOne('SELECT id FROM connect WHERE first_user_id IN (?,?) AND second_user_id IN (?,?)', [$author, $other, $author, $other]);
        $created = $c->get('test.create_manual_transfer')->handle(new CreateManualTransferCommand($connect, $other, $author, 100, Uuid::v4()->toRfc4122()), $author)['body'];
        $transferId = (string) $created['id'];

        $this->db->beginTransaction();
        $updated = $c->get('test.update_manual_transfer')->handle(new UpdateManualTransferCommand($transferId, $author, $other, 200, 1), $author);
        self::assertSame(2, $updated['version']);
        $this->assertBlockedUpdateResult(['author' => $author, 'transfer' => $transferId, 'sender' => $other, 'receiver' => $author, 'amount' => 300, 'version' => 1], 'VERSION_CONFLICT');
        self::assertSame(['amount' => 200, 'version' => 2, 'is_deleted' => false], $this->db->fetchAssociative('SELECT amount,version,is_deleted FROM transfer WHERE id=?', [$transferId]));

        $this->db->beginTransaction();
        $c->get('test.delete_manual_transfer')->handle($transferId, 2, $author);
        $this->assertBlockedUpdateResult(['author' => $author, 'transfer' => $transferId, 'sender' => $other, 'receiver' => $author, 'amount' => 300, 'version' => 2], 'TRANSFER_DELETED');
        self::assertSame(['amount' => 200, 'version' => 3, 'is_deleted' => true], $this->db->fetchAssociative('SELECT amount,version,is_deleted FROM transfer WHERE id=?', [$transferId]));
    }

    /** @param array{author:string,transfer:string,sender:string,receiver:string,amount:int,version:int} $input */
    private function assertBlockedUpdateResult(array $input, string $expected): void
    {
        $process = proc_open([PHP_BINARY, '-r', 'require "tests/bootstrap.php"; \App\Tests\Fixture\Concurrency\ManualTransferUpdateRunner::main();'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        self::assertIsResource($process);
        stream_set_timeout($pipes[1], 12);
        try {
            $pid = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $pid);
            fwrite($pipes[0], json_encode($input, JSON_THROW_ON_ERROR)."\n");
            fflush($pipes[0]);
            $deadline = microtime(true) + 4;
            do {
                $blocked = (int) $this->db->fetchOne('SELECT cardinality(pg_blocking_pids(?))', [$pid]);
            } while (0 === $blocked && microtime(true) < $deadline);
            self::assertGreaterThan(0, $blocked, 'Contender must wait on a real writer lock.');
            $this->db->commit();
            self::assertSame($expected, trim((string) fgets($pipes[1])));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
    }
}
