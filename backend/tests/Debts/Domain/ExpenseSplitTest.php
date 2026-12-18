<?php

declare(strict_types=1);

namespace App\Tests\Debts\Domain;

use App\Debts\Adapter\ExactReceiptArithmetic;
use App\Debts\Domain\ExpenseSplit;
use App\Debts\Domain\Money;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ExpenseSplitTest extends TestCase
{
    /** @return iterable<string,array{string,int,array<string,mixed>,array<string,int>|null}> */
    public static function cases(): iterable
    {
        yield 'percent' => ['percent', 8000, ['a' => 50, 'b' => 30, 'c' => 20], ['a' => 4000, 'b' => 2400, 'c' => 1600]];
        yield 'parts' => ['parts', 10000, ['a' => 2, 'b' => 3], ['a' => 4000, 'b' => 6000]];
        yield 'ceil EUR' => ['parts', 1000, ['a' => 1, 'b' => 1, 'c' => 1], ['a' => 334, 'b' => 334, 'c' => 334]];
        yield 'ceil JPY' => ['parts', 10, ['a' => 1, 'b' => 1, 'c' => 1], ['a' => 4, 'b' => 4, 'c' => 4]];
        yield 'ceil KWD' => ['parts', 10000, ['a' => 1, 'b' => 1, 'c' => 1], ['a' => 3334, 'b' => 3334, 'c' => 3334]];
        yield 'max' => ['parts', Money::MAX_MINOR_UNITS, ['a' => PHP_INT_MAX, 'b' => PHP_INT_MAX, 'c' => PHP_INT_MAX], ['a' => 715827883, 'b' => 715827883, 'c' => 715827883]];
        yield 'unequal parts above integer range' => ['parts', 2, ['a' => PHP_INT_MAX, 'b' => PHP_INT_MAX - 1], ['a' => 2, 'b' => 1]];
        yield 'exact with zero' => ['exact', 3000, ['a' => 1200, 'b' => 1800, 'c' => 0], ['a' => 1200, 'b' => 1800, 'c' => 0]];
        yield 'fractional parts' => ['parts', 1000, ['a' => 1.5], null];
        yield 'fractional percentage' => ['percent', 1000, ['a' => 99.5, 'b' => 0.5], null];
        yield 'negative' => ['parts', 1000, ['a' => 2, 'b' => -1], null];
        yield '99 percent' => ['percent', 1000, ['a' => 99], null];
        yield '101 percent' => ['percent', 1000, ['a' => 101], null];
        yield 'zero denominator' => ['parts', 1000, ['a' => 0], null];
        yield 'short by one' => ['exact', 1000, ['a' => 999], null];
        yield 'over by one' => ['exact', 1000, ['a' => 1001], null];
    }

    /** @param array<string,mixed> $values
     * @param array<string,int>|null $expected
     */
    #[DataProvider('cases')]
    public function testSplit(string $method, int $total, array $values, ?array $expected): void
    {
        if (null === $expected) {
            $this->expectException(InvalidArgumentException::class);
        }
        self::assertSame($expected, (new ExpenseSplit(new ExactReceiptArithmetic()))->calculate($total, $method, $values));
    }
}
