<?php

declare(strict_types=1);

namespace App\Tests\Integration\IdentityAccess;

use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Guests\GuestClaims;
use App\Kernel;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

final class GuestClaimConcurrencyTest extends KernelTestCase
{
    private Connection $db;
    private GuestClaims $claims;
    private string $owner;
    private string $guest;
    private string $first;
    private string $second;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->claims = self::getContainer()->get('test.guest_claims');
        $this->owner = $this->user();
        $this->first = $this->user();
        $this->second = $this->user();
        $this->guest = $this->user($this->owner);
    }

    protected function tearDown(): void
    {
        if ($this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
        $this->db->delete('guest_invitation', ['guest_id' => $this->guest]);
        foreach ([$this->guest, $this->owner, $this->first, $this->second] as $id) {
            $this->db->delete('app_user', ['id' => $id]);
        }
        parent::tearDown();
    }

    private function user(?string $owner = null): string
    {
        $id = Uuid::v4()->toRfc4122();
        $this->db->insert('app_user', [
            'id' => $id, 'name' => 'Concurrent guest claim', 'guest_owner_id' => $owner,
            'email' => null === $owner ? $id.'@example.test' : null,
            'password_hash' => null === $owner ? 'test-only' : null,
            'is_active' => 'true', 'created_at' => '2026-10-01 00:00:00+00',
        ]);

        return $id;
    }

    #[DataProvider('races')]
    public function testContenderWaitsForTheFirstTransactionAndRechecksTheInvitation(bool $revoke): void
    {
        $token = $this->claims->issue($this->owner, $this->guest)['token'];
        $claim = $revoke ? $this->claims->claim($this->first, $token) : null;
        $this->db->beginTransaction();
        if (null !== $claim) {
            $this->claims->revoke($this->owner, $this->guest);
            $command = [$this->owner, $this->guest, $claim['claimId'], $claim['verificationCode']];
        } else {
            $this->claims->claim($this->first, $token);
            $command = [$this->second, $token];
        }

        $process = proc_open(
            [PHP_BINARY, '-r', 'require "tests/bootstrap.php"; \\'.self::class.'::contend();'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__, 3),
        );
        self::assertIsResource($process);
        try {
            stream_set_timeout($pipes[1], 12);
            $pid = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $pid);
            fwrite($pipes[0], json_encode($command, JSON_THROW_ON_ERROR)."\n");
            fflush($pipes[0]);
            $deadline = microtime(true) + 5;
            do {
                usleep(10000);
                $blocked = (int) $this->db->fetchOne('SELECT cardinality(pg_blocking_pids(?))', [$pid]);
            } while (0 === $blocked && microtime(true) < $deadline);
            self::assertGreaterThan(0, $blocked);
            $this->db->commit();
            self::assertSame($revoke ? 'TOKEN_INVALIDATED' : 'TOKEN_USED', trim((string) fgets($pipes[1])));
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            proc_terminate($process);
            proc_close($process);
        }
        self::assertSame($this->first, $this->db->fetchOne('SELECT claimant_id FROM guest_invitation WHERE guest_id = ? AND confirmed_at IS NULL', [$this->guest]));
    }

    /** @return iterable<string,array{bool}> */
    public static function races(): iterable
    {
        yield 'two candidates' => [false];
        yield 'confirm during revocation' => [true];
    }

    public static function contend(): void
    {
        $kernel = new Kernel('test', true);
        $kernel->boot();
        $container = $kernel->getContainer()->get('test.service_container');
        fwrite(STDOUT, (string) $container->get(Connection::class)->fetchOne('SELECT pg_backend_pid()')."\n");
        fflush(STDOUT);
        $claims = $container->get('test.guest_claims');
        $command = json_decode((string) fgets(STDIN), true, 8, JSON_THROW_ON_ERROR);
        try {
            if (2 === count($command)) {
                $claims->claim(...$command);
            } else {
                $claims->confirm(...$command);
            }
            fwrite(STDOUT, "accepted\n");
        } catch (ApplicationFailure $failure) {
            fwrite(STDOUT, $failure->failureCode->value."\n");
        } finally {
            fflush(STDOUT);
            $kernel->shutdown();
        }
    }
}
