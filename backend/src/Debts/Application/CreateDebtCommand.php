<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Debts\Domain\Money;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;

final readonly class CreateDebtCommand
{
    public string $title;
    public string $payerId;
    /** @var array<string,int>|null */
    public ?array $payers;
    /** @var list<string> */ public array $participantIds;
    public string $idempotencyKey;
    /** @var array{method:string,values:array<string,int>}|null */
    public ?array $split;

    /** @param array<array-key,string> $participantIds
     * @param array<string,mixed>|null $split
     * @param array<string,mixed>|null $receipt
     * @param array<mixed>|null        $payers
     */
    public function __construct(string $title, public ?string $description, public int $totalAmount, string $payerId, array $participantIds, public bool $includePayerInSplit, string $idempotencyKey, public ?string $currency = null, public ?string $manualRate = null, public ?array $receipt = null, ?array $split = null, ?array $payers = null)
    {
        if (null !== $payers && ('' !== $payerId || $includePayerInSplit)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        $this->payers = null === $payers ? null : PayerInput::normalize($payers, $totalAmount);
        if (null !== $this->payers) {
            $payerId = array_key_first($this->payers);
        }
        if ((null !== $receipt && (null === $currency || null !== $split)) || '' === trim($title) || $totalAmount < 1 || $totalAmount > Money::MAX_MINOR_UNITS || !self::isUuid($payerId) || !self::isUuid($idempotencyKey) || [] === $participantIds || !array_is_list($participantIds)) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }
        foreach ($participantIds as $id) {
            if (!self::isUuid($id)) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
        }
        $ids = array_map(strtolower(...), $participantIds);
        $payerId = strtolower($payerId);
        if (count(array_unique($ids)) !== count($ids) || (null === $this->payers && in_array($payerId, $ids, true))) {
            throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
        }
        sort($ids, SORT_STRING);
        $this->title = trim($title);
        $this->payerId = $payerId;
        $this->participantIds = $ids;
        $this->idempotencyKey = strtolower($idempotencyKey);
        $this->split = null === $split ? null : ExpenseAllocation::normalize($split);
    }

    public static function isUuid(string $value): bool
    {
        return 1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $value);
    }

    public function canonical(): string
    {
        $data = ['title' => $this->title, 'description' => $this->description, 'totalAmount' => $this->totalAmount, 'payerId' => $this->payerId, 'participantIds' => $this->participantIds, 'includePayerInSplit' => $this->includePayerInSplit];

        if (null !== $this->payers) {
            $data['payers'] = $this->payers;
        }
        if (null !== $this->currency) {
            $data['currency'] = $this->currency;
        }
        if (null !== $this->manualRate) {
            $data['manualRate'] = $this->manualRate;
        }

        if (null !== $this->receipt) {
            $data['receipt'] = $this->receipt;
        }

        if (null !== $this->split) {
            $data['split'] = $this->split;
        }

        return json_encode($data, JSON_THROW_ON_ERROR);
    }
}
