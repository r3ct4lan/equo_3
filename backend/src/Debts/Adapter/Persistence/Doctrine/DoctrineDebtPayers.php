<?php

declare(strict_types=1);

namespace App\Debts\Adapter\Persistence\Doctrine;

use App\Debts\Domain\Debt;
use Doctrine\DBAL\Connection;

final class DoctrineDebtPayers
{
    /** Called only after inserting or locking the debt root. */
    public static function save(Connection $db, Debt $debt): void
    {
        if (null === $debt->payers) {
            return;
        }
        if ($debt->version > 1) {
            $existing = $db->fetchAllKeyValue('SELECT user_id, amount FROM debt_payers WHERE debt_id = ? ORDER BY position', [$debt->id]);
            if ($existing === $debt->payers) {
                return;
            }
            $db->delete('debt_payers', ['debt_id' => $debt->id]);
        }
        $position = 0;
        foreach ($debt->payers as $id => $amount) {
            $db->insert('debt_payers', ['debt_id' => $debt->id, 'user_id' => $id, 'position' => $position++, 'amount' => $amount]);
        }
    }
}
