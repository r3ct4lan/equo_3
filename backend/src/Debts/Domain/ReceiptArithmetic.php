<?php

declare(strict_types=1);

namespace App\Debts\Domain;

interface ReceiptArithmetic
{
    /** @param array<string,int> $values
     * @return string Canonical decimal integer, including sums above PHP_INT_MAX
     */
    public function sum(array $values): string;

    /** @param list<array{int,int,int|string}> $portions Line amount, assigned units and total units */
    public function discountedShare(array $portions, int $total, int $gross): int;
}
