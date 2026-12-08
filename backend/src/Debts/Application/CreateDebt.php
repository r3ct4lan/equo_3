<?php

declare(strict_types=1);

namespace App\Debts\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\Currency\Application\Api\ExchangeMarket;
use App\Debts\Application\Port\DebtIdempotencyPort;
use App\Debts\Application\Port\DebtRepositoryPort;
use App\Debts\Application\Port\DebtRuntimePort;
use App\Debts\Application\Port\ReceiptStorage;
use App\Debts\Domain\Debt;
use App\Debts\Domain\DebtParticipant;
use App\Debts\Domain\Money;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\Transfers\Application\Api\AutomaticShares;

final readonly class CreateDebt
{
    public function __construct(private DebtRepositoryPort $repository, private DebtRuntimePort $runtime, private DebtIdempotencyPort $idempotency, private AccountAccess $accounts, private ConnectAccess $connects, private AutomaticShares $shares, private DebtViews $views, private ExchangeMarket $market, private ReceiptAllocation $allocation, private ReceiptStorage $receipts, private ExpenseAllocation $expenses)
    {
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function handle(CreateDebtCommand $command, string $authorId): array
    {
        if ($authorId !== $command->payerId && !in_array($authorId, $command->participantIds, true)) {
            throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
        }

        return $this->runtime->run(function () use ($command, $authorId): array {
            $scope = 'user:'.$authorId;
            $operation = 'debt.create';
            $stored = $this->idempotency->begin($scope, $operation, $command->idempotencyKey, $command->canonical(), $this->runtime->now());
            if (null !== $stored) {
                $a = $this->accounts->find($authorId, true);
                if (null === $a || !$a->isActive) {
                    throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
                }

                return $stored;
            }
            $users = $command->participantIds;
            if ($command->includePayerInSplit) {
                $users[] = $command->payerId;
            }
            $amounts = null;
            if (null !== $command->receipt) {
                $amounts = $this->allocation->shares($command->receipt, $command->totalAmount, $users);
                $users = array_values(array_filter($users, static fn (string $id): bool => $id === $authorId || isset($amounts[$id])));
                if ([] === array_diff($users, [$command->payerId])) {
                    throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
                }
            }
            $ids = array_values(array_unique([$authorId, $command->payerId, ...$users]));
            sort($ids, SORT_STRING);
            $profileCurrency = 'EUR';
            foreach ($ids as $id) {
                $account = $this->accounts->find($id, true);
                if ($id === $authorId && null !== $account) {
                    $profileCurrency = $account->currency;
                }
                $eligible = $id === $authorId || $this->connects->exists($authorId, $id) || $this->repository->isCoParticipant($authorId, $id);
                if (!$eligible || null === $account) {
                    throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
                }
                if (!$account->isActive) {
                    throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
                }
            }
            $split = $command->split;
            if (null !== $split) {
                $amounts = $this->expenses->shares($split, $command->totalAmount, $users);
                $users = array_values(array_filter($users, static fn (string $id): bool => $id === $authorId || $id === $command->payerId || $amounts[$id] > 0));
                if ([] === array_diff($users, [$command->payerId])) {
                    throw new ApplicationFailure(ApplicationFailureCode::InvalidParticipant);
                }
                $split = ExpenseAllocation::retain($split, $users);
            }
            $now = $this->runtime->now();
            $debtId = $this->runtime->newId();
            $participants = [];
            foreach ($users as $id) {
                $participants[] = new DebtParticipant($this->runtime->newId(), $debtId, $id, $now, actualShareAmount: null === $amounts ? null : ($amounts[$id] ?? 0));
            }
            $currency = $command->currency ?? $profileCurrency;
            $this->market->requireCurrency($currency);
            $targetCurrency = $profileCurrency;
            $this->market->validateManualRate($currency, $targetCurrency, $command->manualRate);
            $rateCurrency = null === $command->manualRate ? null : $targetCurrency;
            $debt = new Debt($debtId, $command->title, $command->description, new Money($command->totalAmount, $currency, $command->manualRate, $rateCurrency), $command->payerId, $authorId, $now, $participants, split: $split);
            $this->repository->save($debt);
            if (null !== $command->receipt) {
                $receipt = ReceiptAllocation::withoutZeroAssignments($command->receipt);
                if (null === $command->receipt['uploadId']) {
                    $this->receipts->saveManual($authorId, $debtId, $receipt);
                } else {
                    $this->receipts->attach($command->receipt['uploadId'], $authorId, $debtId, $receipt);
                }
            }
            $participantIds = array_map(static fn (DebtParticipant $p): string => $p->userId, $participants);
            sort($participantIds, SORT_STRING);
            foreach ($participantIds as $i => $first) {
                foreach (array_slice($participantIds, $i + 1) as $second) {
                    $this->connects->ensurePair($first, $second);
                }
            }
            foreach ($participants as $p) {
                if ($p->userId === $debt->payerId || 0 === $debt->shareFor($p)) {
                    continue;
                }
                $connectId = $this->connects->ensurePair($debt->payerId, $p->userId);
                $this->shares->create($connectId, $debt->payerId, $p->userId, $debt->shareFor($p), $debtId, $p->id, $now, $currency);
            }
            $body = $this->views->detail($debt, $authorId);
            $this->idempotency->complete($scope, $operation, $command->idempotencyKey, 201, $body, $authorId);

            return ['status' => 201, 'body' => $body];
        });
    }
}
