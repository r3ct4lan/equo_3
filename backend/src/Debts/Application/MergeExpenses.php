<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Debts\Application\Api\AccountExpenseMerge;
use App\Debts\Application\Port\DebtRepositoryPort;
use App\Debts\Application\Port\DebtRuntimePort;
use App\Debts\Application\Port\MergeExpenseRepositoryPort;
use App\Transfers\Application\Api\AutomaticShares;

final readonly class MergeExpenses implements AccountExpenseMerge
{
    public function __construct(
        private DebtRepositoryPort $expenses,
        private MergeExpenseRepositoryPort $merge,
        private DebtRuntimePort $runtime,
        private DebtLedger $ledger,
        private AutomaticShares $shares,
    ) {
    }

    public function apply(string $primary, string $joined): array
    {
        $ids = [];
        foreach ($this->merge->expenseIdsFor($joined) as $id) {
            $previous = $this->expenses->find($id, true);
            if (null === $previous) {
                continue;
            }
            $merged = $previous->mergeAccounts($primary, $joined);
            if (null === $merged) {
                $this->shares->removeForDebt($id);
                $this->merge->hide($previous);
                continue;
            }
            $this->merge->replace($previous, $merged, $primary, $joined);
            if (!$merged->isDeleted) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    public function reallocate(array $ids): void
    {
        foreach ($ids as $id) {
            $expense = $this->expenses->find($id, true);
            if (null !== $expense && !$expense->isDeleted) {
                $this->ledger->allocate($expense, $this->runtime->now());
            }
        }
    }
}
