<?php

declare(strict_types=1);

namespace App\Transfers\Application\Api;

use App\Transfers\Domain\DebtObligations;

interface ReconcileShare
{
    public function settlePayments(string $debtId, DebtObligations $plan, ?string $currency): void;

    public function reconcile(string $shareId): void;
}
