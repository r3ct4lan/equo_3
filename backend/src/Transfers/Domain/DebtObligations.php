<?php

declare(strict_types=1);

namespace App\Transfers\Domain;

use InvalidArgumentException;

/**
 * Each repayment consumes both gross limits, regardless of the original
 * pairing. Only the remainder is matched after replaying all repayments.
 */
final class DebtObligations
{
    /** @var array<string,array<string,int>> Debtor => creditor => credited */
    private array $credits = [];

    /**
     * @param array<string,int> $owed
     * @param array<string,int> $due
     */
    private function __construct(private array $owed, private array $due)
    {
    }

    /**
     * @param array<string,int> $contributions
     * @param array<string,int> $shares
     */
    public static function split(array $contributions, array $shares): self
    {
        $owed = [];
        $due = [];
        foreach ($shares as $id => $amount) {
            $net = $amount - ($contributions[$id] ?? 0);
            if ($net > 0) {
                $owed[$id] = $net;
            }
        }
        // A single payer receives every other participant's rounded share,
        // even when a very small total rounds up to their own share.
        if (1 === count($contributions)) {
            $payer = array_key_first($contributions);
            unset($owed[$payer]);

            return new self($owed, [$payer => array_sum($owed)]);
        }
        foreach ($contributions as $id => $amount) {
            $net = $amount - ($shares[$id] ?? 0);
            if ($net > 0) {
                $due[$id] = $net;
            }
        }
        if ([] === $due || [] === $owed) {
            return new self([], []);
        }

        $total = array_sum($owed);
        $basis = array_sum($due);
        if ($total > $basis) {
            foreach ($due as $id => $amount) {
                // The remainder and weight are bounded by the purchase total
                // (int32), even for aggregated rounded shares.
                $due[$id] = intdiv($total, $basis) * $amount
                    + intdiv(($total % $basis) * $amount + $basis - 1, $basis);
            }
            $largest = self::largest($owed);
            $owed[$largest] += array_sum($due) - $total;
        }

        return new self($owed, $due);
    }

    /** @param iterable<Transfer> $shares */
    public static function fromShares(iterable $shares): self
    {
        $owed = [];
        $due = [];
        foreach ($shares as $share) {
            if ($share->isDeleted) {
                continue;
            }
            $owed[$share->receiverId] = ($owed[$share->receiverId] ?? 0) + $share->amount;
            $due[$share->senderId] = ($due[$share->senderId] ?? 0) + $share->amount;
        }

        return new self($owed, $due);
    }

    public function available(string $debtor, string $creditor): int
    {
        return min($this->owed[$debtor] ?? 0, $this->due[$creditor] ?? 0);
    }

    /** A settled role stays present at zero. An excluded role has no entry. */
    public function hasRoles(string $debtor, string $creditor): bool
    {
        return isset($this->owed[$debtor], $this->due[$creditor]);
    }

    public function credit(string $debtor, string $creditor, int $amount): void
    {
        if (0 === $amount) {
            return;
        }
        if ($amount < 0 || $amount > $this->available($debtor, $creditor)) {
            throw new InvalidArgumentException('Credit exceeds an outstanding obligation.');
        }
        $this->owed[$debtor] -= $amount;
        $this->due[$creditor] -= $amount;
        $this->credits[$debtor][$creditor] = ($this->credits[$debtor][$creditor] ?? 0) + $amount;
    }

    /** @return array<string,array<string,array{amount:int,credited:int}>> Debtor => creditor => exposure */
    public function pairs(): array
    {
        $pairs = [];
        foreach ($this->credits as $debtor => $payments) {
            foreach ($payments as $creditor => $amount) {
                $pairs[$debtor][$creditor] = ['amount' => $amount, 'credited' => $amount];
            }
        }
        $owed = array_filter($this->owed);
        $due = array_filter($this->due);
        while ([] !== $owed && [] !== $due) {
            $debtor = self::largest($owed);
            $creditor = self::largest($due);
            $match = min($owed[$debtor], $due[$creditor]);
            $paid = $this->credits[$debtor][$creditor] ?? 0;
            $pairs[$debtor][$creditor] = ['amount' => $paid + $match, 'credited' => $paid];
            $owed[$debtor] -= $match;
            $due[$creditor] -= $match;
            if (0 === $owed[$debtor]) {
                unset($owed[$debtor]);
            }
            if (0 === $due[$creditor]) {
                unset($due[$creditor]);
            }
        }

        return $pairs;
    }

    /** @param non-empty-array<string,int> $values */
    private static function largest(array $values): string
    {
        $id = array_key_first($values);
        foreach ($values as $key => $value) {
            if ($value > $values[$id] || ($value === $values[$id] && $key < $id)) {
                $id = $key;
            }
        }

        return $id;
    }
}
