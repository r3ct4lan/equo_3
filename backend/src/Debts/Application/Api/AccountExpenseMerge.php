<?php

declare(strict_types=1);

namespace App\Debts\Application\Api;

interface AccountExpenseMerge
{
    /** @return list<string> Active expenses to settle after the ledger moves both accounts' transfers. */
    public function apply(string $primary, string $joined): array;

    /** @param list<string> $ids */
    public function reallocate(array $ids): void;
}
