<?php

declare(strict_types=1);

namespace App\Tests\Debts\Domain;

use App\Debts\Application\CreateDebtCommand;
use App\Debts\Application\UpdateDebtCommand;
use App\Debts\Domain\Debt;
use App\Debts\Domain\DebtParticipant;
use App\Debts\Domain\DebtUpdate;
use App\Debts\Domain\DebtUpdateFailure;
use App\Debts\Domain\DebtUpdateRejected;
use App\Debts\Domain\Money;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DebtPayersTest extends TestCase
{
    private const string FIRST = '001a0000-0000-4000-8000-000000000001';
    private const string SECOND = '002b0000-0000-4000-8000-000000000002';

    /** @param array<mixed> $payers */
    private function command(array $payers): CreateDebtCommand
    {
        return new CreateDebtCommand('Tickets', null, 9000, '', [self::FIRST], false, self::SECOND, payers: $payers);
    }

    public function testNormalizedContributionOrderAndAmountsArePartOfIdempotency(): void
    {
        $a = ['userId' => self::FIRST, 'amount' => 6000];
        $b = ['userId' => self::SECOND, 'amount' => 3000];
        $command = $this->command([$a, $b]);
        self::assertSame([self::FIRST => 6000, self::SECOND => 3000], $command->payers);
        self::assertSame($command->canonical(), $this->command([['amount' => 6000, 'userId' => strtoupper(self::FIRST)], $b])->canonical());
        self::assertNotSame($command->canonical(), $this->command([$b, $a])->canonical());
        self::assertNotSame($command->canonical(), $this->command([[...$a, 'amount' => 4500], [...$b, 'amount' => 4500]])->canonical());
        $update = new UpdateDebtCommand(self::FIRST, 'Tickets', null, 9000, [self::FIRST], false, 1, payers: [$a, $b]);
        self::assertSame($command->payers, $update->changes->payers);
    }

    /** @return iterable<array{array<mixed>}> */
    public static function invalidPayers(): iterable
    {
        $first = ['userId' => self::FIRST, 'amount' => 6000];
        $second = ['userId' => self::SECOND, 'amount' => 3000];
        yield [[]];
        yield [[$first, null]];
        yield [[$first, ['userId' => self::SECOND]]];
        yield [[$first, [...$second, 'currency' => 'EUR']]];
        yield [[$first, [...$second, 'userId' => strtoupper(self::FIRST)]]];
        yield [[$first, [...$second, 'userId' => '']]];
        yield [['person' => ['userId' => self::FIRST, 'amount' => 9000]]];
        yield [[['userId' => self::FIRST, 'amount' => 9000], [...$second, 'amount' => 0]]];
        foreach ([null, -1, 2999, 3001, 3000.0, '3000', false, 2147483648] as $amount) {
            yield [[$first, [...$second, 'amount' => $amount]]];
        }
    }

    /** @param array<mixed> $payers */
    #[DataProvider('invalidPayers')]
    public function testInvalidPayersAreRejected(array $payers): void
    {
        $this->expectException(ApplicationFailure::class);
        $this->command($payers);
    }

    private function tickets(): Debt
    {
        $now = new DateTimeImmutable();

        return new Debt('id', 'Tickets', null, new Money(9000), 'b', 'a', $now, [
            new DebtParticipant('a1', 'id', 'a', $now, actualShareAmount: 4000),
            new DebtParticipant('v1', 'id', 'v', $now, actualShareAmount: 5000),
        ], payers: ['b' => 3000, 'a' => 6000]);
    }

    public function testActiveAuthorMayChangeInactivePayerAmountAndReplaceWithoutLosingShares(): void
    {
        $debt = $this->tickets();
        $active = ['a' => true, 'g' => true, 'b' => false, 'v' => true];
        $eligible = array_fill_keys(array_keys($active), true);
        $change = static fn (string $user): DebtUpdate => new DebtUpdate('Tickets', null, new Money(9000), ['a', 'v'], false, payers: [$user => 2500, 'a' => 6500]);
        $next = $debt->revise($change('b'), 'a', 1, $active, $eligible, static fn (): string => 'unused', $debt->createdAt);
        self::assertSame($debt->participants, $next->participants);
        self::assertFalse($next->hasSameSplitAs($debt));
        self::assertTrue($next->accessibleTo('b'));
        self::assertSame($next, $next->revise($change('b'), 'a', 2, $active, $eligible, static fn (): string => 'unused', $debt->createdAt));
        self::assertTrue($next->remove('a', 2, $active)->accessibleTo('b'));
        $replaced = $next->revise($change('g'), 'a', 2, $active, $eligible, static fn (): string => 'unused', $debt->createdAt);
        self::assertFalse($replaced->accessibleTo('b'));
        self::assertTrue($replaced->accessibleTo('g'));
        self::assertSame(3, $replaced->version);
        try {
            $replaced->revise($change('b'), 'a', 3, $active, $eligible, static fn (): string => 'unused', $debt->createdAt);
            self::fail('Restoring an inactive payer must fail.');
        } catch (DebtUpdateRejected $error) {
            self::assertSame(DebtUpdateFailure::InactiveParticipant, $error->reason);
        }
    }

    public function testMergeSumsContributionsAndKeepsRemainingRoles(): void
    {
        $debt = $this->tickets();
        $merged = $debt->mergeAccounts('a', 'b');
        self::assertNotNull($merged);
        self::assertSame(['a' => 9000], $merged->payers);
        self::assertSame('a', $merged->payerId);
        self::assertFalse($merged->accessibleTo('b'));
        self::assertNull($merged->mergeAccounts('a', 'v'));
        $outside = $debt->mergeAccounts('a', 'v');
        self::assertNotNull($outside);
        self::assertTrue($outside->accessibleTo('b'));
        self::assertSame(9000, $outside->uniformShare());
    }
}
