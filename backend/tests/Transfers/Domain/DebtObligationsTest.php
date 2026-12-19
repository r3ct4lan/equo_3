<?php

declare(strict_types=1);

namespace App\Tests\Transfers\Domain;

use App\Transfers\Domain\DebtObligations;
use App\Transfers\Domain\Transfer;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DebtObligationsTest extends TestCase
{
    /**
     * @param array<string,int>               $payments
     * @param array<string,int>               $shares
     * @param array<string,array<string,int>> $expected
     */
    #[DataProvider('examples')]
    public function testSplit(array $payments, array $shares, array $expected): void
    {
        $result = [];
        foreach (DebtObligations::split($payments, $shares)->pairs() as $debtor => $pairs) {
            foreach ($pairs as $creditor => $pair) {
                self::assertSame(0, $pair['credited']);
                $result[$debtor][$creditor] = $pair['amount'];
            }
        }
        self::assertEquals($expected, $result);
    }

    /** @return iterable<string,array{array<string,int>,array<string,int>,array<string,array<string,int>>}> */
    public static function examples(): iterable
    {
        yield 'dinner' => [['A' => 7000, 'B' => 5000], ['A' => 4000, 'B' => 4000, 'V' => 4000], ['V' => ['A' => 3000, 'B' => 1000]]];
        yield 'equal with reversed inputs' => [['B' => 4000, 'A' => 4000], ['V' => 2000, 'G' => 2000, 'A' => 2000, 'B' => 2000], ['G' => ['A' => 2000], 'V' => ['B' => 2000]]];
        yield 'reselect largest after each match' => [['A' => 700, 'B' => 300], ['C' => 400, 'D' => 350, 'E' => 250], ['C' => ['A' => 400], 'D' => ['A' => 300, 'B' => 50], 'E' => ['B' => 250]]];
        yield 'payer outside split' => [['A' => 6000, 'B' => 3000], ['A' => 4500, 'V' => 4500], ['V' => ['A' => 1500, 'B' => 3000]]];
        yield 'payer owes too' => [['A' => 8000, 'B' => 1000], ['A' => 3000, 'B' => 3000, 'V' => 3000], ['V' => ['A' => 3000], 'B' => ['A' => 2000]]];
        yield 'closed' => [['A' => 3000, 'B' => 3000], ['A' => 3000, 'B' => 3000], []];
        yield 'coffee' => [['A' => 500, 'B' => 500], ['A' => 334, 'B' => 334, 'V' => 334], ['V' => ['A' => 167, 'B' => 167]]];
        yield 'coffee with upward rounding' => [['A' => 502, 'B' => 502], ['A' => 335, 'B' => 335, 'V' => 335], ['V' => ['A' => 168, 'B' => 168]]];
        yield 'one-cent legacy' => [['A' => 1], ['A' => 1, 'B' => 1, 'V' => 1], ['B' => ['A' => 1], 'V' => ['A' => 1]]];
        yield 'no net creditors' => [['A' => 1, 'B' => 1], ['A' => 1, 'B' => 1, 'V' => 1], []];
        yield 'maximum total' => [['A' => 2147483646, 'B' => 1], ['V' => 2147483648], ['V' => ['A' => 2147483647, 'B' => 2]]];
    }

    public function testPaymentToAnotherCreditorChangesOnlyUnsettledPairs(): void
    {
        $plan = DebtObligations::split(['A' => 4000, 'B' => 4000], ['A' => 2000, 'B' => 2000, 'C' => 2000, 'D' => 2000]);
        self::assertSame(2000, $plan->available('C', 'B'));
        $plan->credit('C', 'B', 1250);
        $plan->credit('C', 'B', 750);
        self::assertSame(0, $plan->available('C', 'A'));
        self::assertSame(0, $plan->available('D', 'B'));
        self::assertSame(['C' => ['B' => ['amount' => 2000, 'credited' => 2000]], 'D' => ['A' => ['amount' => 2000, 'credited' => 0]]], $plan->pairs());
        $this->expectException(InvalidArgumentException::class);
        $plan->credit('D', 'B', 1);
    }

    public function testReplayRestoresGrossLimitsAfterReallocationAndSkipsSupersededPairs(): void
    {
        $transfer = static fn (string $from, string $to, bool $deleted, int $credit): Transfer => new Transfer($from.$to, 'pair', $from, $to, 2000, 'DEBT_SHARE', null, new DateTimeImmutable(), 'expense', $to, isDeleted: $deleted, creditedAmount: $credit);
        $plan = DebtObligations::fromShares([$transfer('B', 'C', false, 2000), $transfer('A', 'D', false, 0), $transfer('A', 'C', true, 0)]);
        $plan->credit('C', 'A', 1000);
        self::assertSame(['amount' => 2000, 'credited' => 1000], $plan->pairs()['C']['A']);
        self::assertSame(['amount' => 2000, 'credited' => 0], $plan->pairs()['D']['B']);
    }
}
