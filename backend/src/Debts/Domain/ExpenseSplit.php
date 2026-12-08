<?php

declare(strict_types=1);

namespace App\Debts\Domain;

use Brick\Math\BigInteger;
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

        return array_map(fn (array $portion): int => $this->math->discountedShare([$portion], $total, $total), self::portions($total, $method, $values));
    }

    /** @param array<string,mixed> $values
     * @return array<string,array{int,int,int|string}>
     */
    public static function portions(int $amount, string $method, array $values): array
    {
        if ([] === $values || !in_array($method, ['percent', 'parts', 'exact'], true)) {
            throw new InvalidArgumentException('Invalid split.');
        }

        $sum = BigInteger::zero();
        foreach ($values as $value) {
            if (!is_int($value) || $value < 0) {
                throw new InvalidArgumentException('Split values must be non-negative integers.');
            }
            $sum = $sum->plus($value);
        }

        $valid = match ($method) {
            'percent' => $sum->isEqualTo(100),
            'exact' => $sum->isEqualTo($amount),
            default => !$sum->isZero(),
        };
        if (!$valid) {
            throw new InvalidArgumentException('Split values do not reconcile.');
        }

        $denominator = (string) $sum;
        $portions = [];
        foreach ($values as $id => $value) {
            assert(is_int($value));
            $portions[$id] = 'exact' === $method ? [$value, 1, 1] : [$amount, $value, $denominator];
        }

        return $portions;
    }
}
