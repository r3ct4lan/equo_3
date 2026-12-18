<?php

declare(strict_types=1);

namespace App\Debts\Domain;

use InvalidArgumentException;

final readonly class ExpenseSplit
{
    public function __construct(private ReceiptArithmetic $math)
    {
    }

    /** @param array<string,mixed> $values
     * @return array<string,int>
     */
    public function calculate(int $total, string $method, array $values): array
    {
        if ($total < 1 || $total > Money::MAX_MINOR_UNITS) {
            throw new InvalidArgumentException('Invalid expense total.');
        }

        return array_map(fn (array $portion): int => $this->math->discountedShare([$portion], $total, $total), self::portions($total, $method, $values, $this->math));
    }

    /** @param array<string,mixed> $values
     * @return array<string,array{int,int,int|string}>
     */
    public static function portions(int $amount, string $method, array $values, ReceiptArithmetic $math): array
    {
        if ([] === $values || !in_array($method, ['percent', 'parts', 'exact'], true)) {
            throw new InvalidArgumentException('Invalid split.');
        }

        $weights = [];
        foreach ($values as $id => $value) {
            if (!is_int($value) || $value < 0) {
                throw new InvalidArgumentException('Split values must be non-negative integers.');
            }
            $weights[$id] = $value;
        }

        $sum = $math->sum($weights);
        $valid = match ($method) {
            'percent' => '100' === $sum,
            'exact' => (string) $amount === $sum,
            default => '0' !== $sum,
        };
        if (!$valid) {
            throw new InvalidArgumentException('Split values do not reconcile.');
        }

        $portions = [];
        foreach ($weights as $id => $value) {
            $portions[$id] = 'exact' === $method ? [$value, 1, 1] : [$amount, $value, $sum];
        }

        return $portions;
    }
}
