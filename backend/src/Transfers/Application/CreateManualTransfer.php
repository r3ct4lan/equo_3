<?php

declare(strict_types=1);

namespace App\Transfers\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\Currency\Application\Api\ExchangeMarket;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\Transfers\Application\Port\TransferIdempotencyPort;
use App\Transfers\Application\Port\TransferRepositoryPort;
use App\Transfers\Application\Port\TransferRuntimePort;
use App\Transfers\Domain\Transfer;

final readonly class CreateManualTransfer
{
    public function __construct(private TransferRepositoryPort $repository, private TransferRuntimePort $runtime, private TransferIdempotencyPort $idempotency, private AccountAccess $accounts, private ConnectAccess $connects, private TransferQueries $queries, private ExchangeMarket $market, private ShareService $shares)
    {
    }

    /** @return array{status:int,body:array<string,mixed>} */
    public function handle(CreateManualTransferCommand $command, string $authorId): array
    {
        if (!$this->connects->isSide($command->connectId, $authorId)) {
            throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
        }

        return $this->runtime->run(function () use ($command, $authorId): array {
            $scope = 'user:'.$authorId;
            $operation = 'transfer.create';
            $stored = $this->idempotency->begin($scope, $operation, $command->idempotencyKey, $command->canonical(), $this->runtime->now());
            if (null !== $stored) {
                $author = $this->accounts->find($authorId, true);
                if (null === $author || !$author->isActive) {
                    throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
                }

                return $stored;
            }
            if (!$this->connects->isPair($command->connectId, $command->senderId, $command->receiverId) || !in_array($authorId, [$command->senderId, $command->receiverId], true)) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
            $relatedId = null === $command->relatedTransferId ? null : strtolower($command->relatedTransferId);
            $debtId = null === $command->relatedDebtId ? null : strtolower($command->relatedDebtId);
            $targets = $this->shares->lockTargets(null, $relatedId, $debtId);
            $ids = [$command->senderId, $command->receiverId];
            sort($ids, SORT_STRING);
            $profileCurrency = 'EUR';
            foreach ($ids as $id) {
                $account = $this->accounts->find($id, true);
                if ($id === $authorId && null !== $account) {
                    $profileCurrency = $account->currency;
                }
                if (null === $account || !$account->isActive) {
                    throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
                }
            }
            $linkedCurrency = $this->shares->targetCurrency($targets, null, $relatedId, $debtId, $command->connectId, $command->senderId, $command->receiverId);
            $currency = $command->currency ?? $profileCurrency;
            $this->market->requireCurrency($currency);
            $targetCurrency = $linkedCurrency ?? $profileCurrency;
            $this->market->validateManualRate($currency, $targetCurrency, $command->manualRate);
            $rateCurrency = null === $command->manualRate ? null : $targetCurrency;
            $settlementRate = null === $linkedCurrency ? null : ($command->manualRate ?? $this->market->quote($currency, $targetCurrency));
            $transfer = Transfer::manual($this->runtime->newId(), $command->connectId, $command->senderId, $command->receiverId, $command->amount, $authorId, $this->runtime->now(), $relatedId, $currency, $command->manualRate, $rateCurrency, $settlementRate, $debtId);
            $this->repository->save($transfer);
            $this->shares->replay($targets);
            $body = $this->queries->detail($transfer->id, $authorId);
            $this->idempotency->complete($scope, $operation, $command->idempotencyKey, 201, $body, $authorId);

            return ['status' => 201, 'body' => $body];
        });
    }
}
