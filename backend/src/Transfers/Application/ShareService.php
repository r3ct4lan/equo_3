<?php

declare(strict_types=1);

namespace App\Transfers\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\Transfers\Application\Api\AutomaticShares;
use App\Transfers\Application\Port\TransferRepositoryPort;
use App\Transfers\Application\Port\TransferRuntimePort;
use App\Transfers\Domain\DebtObligations;
use App\Transfers\Domain\Transfer;
use DateTimeImmutable;
use LogicException;

final readonly class ShareService implements AutomaticShares
{
    public function __construct(private TransferRepositoryPort $repository, private TransferRuntimePort $runtime, private ConnectAccess $connects)
    {
    }

    public function allocate(string $debtId, array $contributions, array $participants, DateTimeImmutable $now, string $currency): void
    {
        $plan = DebtObligations::split($contributions, array_column($participants, 'amount', 'userId'));
        $this->apply($debtId, $plan, $this->repository->sharesForDebt($debtId), array_column($participants, 'participantId', 'userId'), $now, $currency);
    }

    public function removeForDebt(string $debtId): void
    {
        $this->apply($debtId, DebtObligations::fromShares([]), $this->repository->sharesForDebt($debtId), [], $this->runtime->now(), null);
    }

    /**
     * Lock roots before users and transfers, matching UpdateDebt. A relink
     * locks the old and new expense in the same order in either direction.
     *
     * @return array<string,array{currency:string,isDeleted:bool}>
     */
    public function lockTargets(?Transfer $old, ?string $shareId = null, ?string $debtId = null): array
    {
        $ids = [$debtId, $old?->relatedDebtId];
        foreach (array_unique([$shareId, $old?->relatedTransferId]) as $id) {
            if (null !== $id) {
                $ids[] = $this->repository->find($id)?->debtId;
            }
        }
        $ids = array_unique(array_filter($ids));
        sort($ids, SORT_STRING);
        $targets = [];
        foreach ($ids as $id) {
            $target = $this->repository->lockDebt($id);
            if (null !== $target) {
                $targets[$id] = $target;
            }
        }

        return $targets;
    }

    /** @param array<string,array{currency:string,isDeleted:bool}> $targets */
    public function targetCurrency(array $targets, ?Transfer $old, ?string $shareId, ?string $debtId, string $connectId, string $sender, string $receiver): ?string
    {
        if (null !== $shareId) {
            $share = $this->repository->find($shareId);
            if (null === $share || 'DEBT_SHARE' !== $share->type || $share->connectId !== $connectId || !isset($targets[$share->debtId])
                || ($share->isDeleted && $old?->relatedTransferId !== $shareId) || $share->senderId !== $receiver || $share->receiverId !== $sender) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }

            return $share->currency;
        }
        if (null === $debtId) {
            return null;
        }
        $kept = $old?->relatedDebtId === $debtId && $sender === $old->senderId && $receiver === $old->receiverId;
        if (!isset($targets[$debtId]) || (!$kept && ($targets[$debtId]['isDeleted'] || 0 === DebtObligations::fromShares($this->repository->sharesForDebt($debtId))->available($sender, $receiver)))) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }

        return $targets[$debtId]['currency'];
    }

    /** @param array<string,array{currency:string,isDeleted:bool}> $targets */
    public function replay(array $targets): void
    {
        foreach ($targets as $id => $target) {
            $shares = $this->repository->sharesForDebt($id);
            $participants = [];
            foreach ($shares as $share) {
                if (!$share->isDeleted && null !== $share->debtParticipantId) {
                    $participants[$share->receiverId] = $share->debtParticipantId;
                }
            }
            $plan = DebtObligations::fromShares($target['isDeleted'] ? [] : $shares);
            $this->apply($id, $plan, $shares, $participants, $this->runtime->now(), $target['isDeleted'] ? null : $target['currency']);
        }
    }

    /**
     * @param list<Transfer>       $shares
     * @param array<string,string> $participants
     */
    private function apply(string $debtId, DebtObligations $plan, array $shares, array $participants, DateTimeImmutable $now, ?string $currency): void
    {
        $this->repository->settlePayments($debtId, $plan, $currency);
        $pairs = $plan->pairs();
        foreach ($shares as $old) {
            $pair = $pairs[$old->receiverId][$old->senderId] ?? null;
            unset($pairs[$old->receiverId][$old->senderId]);
            $next = $old->recalculateShare($pair['amount'] ?? $old->amount, null === $pair);
            $credited = $pair['credited'] ?? 0;
            if ($next !== $old || $credited !== $old->creditedAmount) {
                $this->repository->updateShare($next, $credited);
            }
        }
        foreach ($pairs as $debtor => $creditors) {
            foreach ($creditors as $creditor => $pair) {
                if (null === $currency || !isset($participants[$debtor])) {
                    throw new LogicException('An obligation requires an active participant and currency.');
                }
                $connect = $this->connects->ensurePair($creditor, $debtor);
                $this->repository->save(new Transfer($this->runtime->newId(), $connect, $creditor, $debtor, $pair['amount'], 'DEBT_SHARE', null, $now, $debtId, $participants[$debtor], currency: $currency, creditedAmount: $pair['credited']));
            }
        }
    }

    public function forDebt(string $debtId): array
    {
        return $this->repository->shareBalances($debtId);
    }

    public function obligations(string $debtId): array
    {
        $obligations = [];
        foreach ($this->repository->sharesForDebt($debtId) as $share) {
            if (!$share->isDeleted) {
                $obligations[] = ['transferId' => $share->id, 'creditorId' => $share->senderId, 'debtorId' => $share->receiverId, 'connectId' => $share->connectId, 'amount' => $share->amount, 'remainingAmount' => $share->amount - $share->creditedAmount];
            }
        }

        return $obligations;
    }
}
