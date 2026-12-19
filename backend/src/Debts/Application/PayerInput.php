<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Debts\Domain\Debt;
use App\Debts\Domain\Money;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;

final class PayerInput
{
    /**
     * @param array<mixed> $payers
     *
     * @return non-empty-array<string,int>
     */
    public static function normalize(array $payers, int $total): array
    {
        if (!array_is_list($payers)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        $paid = [];
        foreach ($payers as $payer) {
            if (!is_array($payer) || 2 !== count($payer)
                || !is_string($payer['userId'] ?? null) || !CreateDebtCommand::isUuid($payer['userId'])
                || !is_int($payer['amount'] ?? null) || $payer['amount'] < 1 || $payer['amount'] > Money::MAX_MINOR_UNITS) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
            $id = strtolower($payer['userId']);
            if (isset($paid[$id])) {
                throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
            }
            $paid[$id] = $payer['amount'];
        }
        if ([] === $paid || !Debt::validContributions($paid, $total)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }

        return $paid;
    }
}
