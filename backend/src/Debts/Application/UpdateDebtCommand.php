<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Debts\Domain\DebtUpdate;
use App\Debts\Domain\Money;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;

final readonly class UpdateDebtCommand
{
    public string $debtId;
    public DebtUpdate $changes;
    public bool $splitSpecified;
    /** @var array{method:string,values:array<string,int>}|null */
    public ?array $split;

    /** @param array<array-key,string> $participantIds
     * @param array<string,mixed>|null $split
     * @param array<string,mixed>|null $receipt
     * @param array<mixed>|null        $payers
     */
    public function __construct(string $debtId, string $title, ?string $description, int $amount, array $participantIds, bool $includePayerInSplit, public int $expectedVersion, public ?string $currency = null, public ?string $manualRate = null, public bool $rateSpecified = false, public ?array $receipt = null, ?array $split = null, ?array $payers = null)
    {
        if (!CreateDebtCommand::isUuid($debtId) || '' === trim($title) || $amount < 1 || $amount > Money::MAX_MINOR_UNITS || $expectedVersion < 1 || $expectedVersion > 2147483647) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        foreach ($participantIds as $id) {
            if (!CreateDebtCommand::isUuid($id)) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
        }
        if (!array_is_list($participantIds) || (null !== $payers && $includePayerInSplit) || (null !== $receipt && null !== $split)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        $this->splitSpecified = null !== $split;
        $this->split = null === $split ? null : ExpenseAllocation::normalize($split);
        $this->debtId = strtolower($debtId);
        $ids = array_map(strtolower(...), $participantIds);
        sort($ids, SORT_STRING);
        $this->changes = new DebtUpdate($title, $description, new Money($amount), $ids, $includePayerInSplit, payers: null === $payers ? null : PayerInput::normalize($payers, $amount));
    }
}
