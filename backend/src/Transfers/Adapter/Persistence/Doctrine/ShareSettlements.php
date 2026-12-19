<?php

declare(strict_types=1);

namespace App\Transfers\Adapter\Persistence\Doctrine;

use App\Currency\Application\Api\CurrencyArithmetic;
use App\Transfers\Application\Api\ReconcileShare;
use App\Transfers\Domain\DebtObligations;
use Doctrine\DBAL\Connection;

final readonly class ShareSettlements implements ReconcileShare
{
    public function __construct(private Connection $db, private CurrencyArithmetic $arithmetic)
    {
    }

    // The original share link survives reassignment. Its debtor and creditor
    // still consume the same limits as a payment linked to the expense itself.
    public function settlePayments(string $debtId, DebtObligations $plan, ?string $currency): void
    {
        $payments = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT id, amount, currency, settlement_rate, sender_id, receiver_id, credited_amount, excess_amount, related_transfer_id
            FROM transfer
            WHERE (related_debt_id=:debt OR related_transfer_id IN (SELECT id FROM transfer WHERE debt_id=:debt))
              AND settlement_rate IS NOT NULL AND NOT is_deleted AND NOT hidden_by_merge
            ORDER BY settlement_position NULLS FIRST, created_at, id FOR UPDATE
            SQL, ['debt' => $debtId]);
        foreach ($payments as $row) {
            $debtor = $row['sender_id'];
            $creditor = $row['receiver_id'];
            $credit = 0;
            $excess = null;
            // A legacy link to a removed share retains its history but the
            // payment is standalone. A fully paid share still allows excess.
            if (null !== $currency && (null === $row['related_transfer_id'] || $plan->hasRoles($debtor, $creditor))) {
                $allocation = $this->arithmetic->settle((int) $row['amount'], $plan->available($debtor, $creditor), $row['currency'], $currency, $row['settlement_rate']);
                $credit = $allocation['credited'];
                $excess = $allocation['excess'];
                $plan->credit($debtor, $creditor, $credit);
            }
            if ($row['credited_amount'] !== $credit || $row['excess_amount'] !== $excess) {
                $this->db->update('transfer', ['credited_amount' => $credit, 'excess_amount' => $excess], ['id' => $row['id']]);
            }
        }
    }

    /** Legacy merge combines two shares before their account IDs move. */
    public function reconcile(string $shareId): void
    {
        $share = $this->db->fetchAssociative("SELECT amount, currency, is_deleted, hidden_by_merge FROM transfer WHERE id = ? AND type = 'DEBT_SHARE' FOR UPDATE", [$shareId]);
        if (false === $share) {
            return;
        }
        $active = !$share['is_deleted'] && !$share['hidden_by_merge'];
        $remaining = (int) $share['amount'];
        $payments = $this->db->fetchAllAssociative('SELECT id, amount, currency, settlement_rate, is_deleted, hidden_by_merge FROM transfer WHERE related_transfer_id = ? AND settlement_rate IS NOT NULL ORDER BY settlement_position NULLS FIRST, created_at, id FOR UPDATE', [$shareId]);
        foreach ($payments as $payment) {
            $credit = 0;
            $excess = null;
            if ($active && !$payment['is_deleted'] && !$payment['hidden_by_merge']) {
                $allocation = $this->arithmetic->settle((int) $payment['amount'], $remaining, $payment['currency'], $share['currency'], $payment['settlement_rate']);
                $credit = $allocation['credited'];
                $excess = $allocation['excess'];
                $remaining -= $credit;
            }
            $this->db->update('transfer', ['credited_amount' => $credit, 'excess_amount' => $excess], ['id' => $payment['id']]);
        }
        $this->db->update('transfer', ['credited_amount' => (int) $share['amount'] - $remaining], ['id' => $shareId]);
    }
}
