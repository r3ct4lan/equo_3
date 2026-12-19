<?php

declare(strict_types=1);

namespace App\Debts\Adapter\Persistence\Doctrine;

use App\Debts\Application\Port\DebtRepositoryPort;
use App\Debts\Domain\Debt;
use App\Debts\Domain\DebtParticipant;
use App\Debts\Domain\Money;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class DoctrineDebtRepository implements DebtRepositoryPort
{
    public function __construct(private Connection $db)
    {
    }

    public function page(string $viewerId, int $limit, ?DateTimeImmutable $before, ?string $beforeId, bool $activeOnly = false): array
    {
        $sql = 'SELECT d.id FROM debt d WHERE NOT d.hidden_by_merge AND '.($activeOnly ? 'd.is_deleted=false AND ' : '').'(d.created_by_id=:user OR d.payer_id=:user OR EXISTS (SELECT 1 FROM debt_payers c WHERE c.debt_id=d.id AND c.user_id=:user) OR EXISTS (SELECT 1 FROM debt_participant p WHERE p.debt_id=d.id AND p.user_id=:user AND p.is_deleted=false))';
        $params = ['user' => $viewerId];
        if (null !== $before) {
            $sql .= ' AND (d.created_at,d.id) < (:before,:id)';
            $params['before'] = $before->format('Y-m-d H:i:sP');
            $params['id'] = $beforeId;
        }
        $sql .= ' ORDER BY d.created_at DESC,d.id DESC LIMIT '.(int) $limit;
        $result = [];
        foreach ($this->db->fetchFirstColumn($sql, $params) as $id) {
            $debt = $this->find((string) $id);
            if (null !== $debt) {
                $result[] = $debt;
            }
        }

        return $result;
    }

    public function save(Debt $debt): void
    {
        $this->db->insert('debt', ['id' => $debt->id, 'title' => $debt->title, 'description' => $debt->description, 'currency' => $debt->totalAmount->currency, 'manual_rate' => $debt->totalAmount->manualRate, 'rate_currency' => $debt->totalAmount->rateCurrency, 'total_amount' => $debt->totalAmount->minorUnits, 'payer_id' => $debt->payerId, 'created_by_id' => $debt->createdById, 'created_at' => $debt->createdAt->format('Y-m-d H:i:sP'), 'is_deleted' => $debt->isDeleted, 'version' => $debt->version, 'split' => null === $debt->split ? null : json_encode($debt->split, JSON_THROW_ON_ERROR)], ['is_deleted' => 'boolean']);
        DoctrineDebtPayers::save($this->db, $debt);
        foreach ($debt->participants as $p) {
            $this->db->insert('debt_participant', ['id' => $p->id, 'debt_id' => $debt->id, 'user_id' => $p->userId, 'created_at' => $p->createdAt->format('Y-m-d H:i:sP'), 'is_deleted' => $p->isDeleted, 'actual_share_amount' => $p->actualShareAmount], ['is_deleted' => 'boolean']);
        }
    }

    public function find(string $id, bool $forUpdate = false): ?Debt
    {
        $row = $this->db->fetchAssociative($forUpdate ? 'SELECT * FROM debt WHERE id=? AND NOT hidden_by_merge FOR UPDATE' : "SELECT d.*, (SELECT COALESCE(jsonb_agg(to_jsonb(p) ORDER BY p.created_at,p.id),'[]'::jsonb) FROM debt_participant p WHERE p.debt_id=d.id) AS participant_rows, (SELECT jsonb_agg(to_jsonb(c) ORDER BY c.position) FROM debt_payers c WHERE c.debt_id=d.id) AS payer_rows FROM debt d WHERE d.id=? AND NOT d.hidden_by_merge", [$id]);
        if (false === $row) {
            return null;
        }
        /** @var list<array<string,mixed>> $rows */
        $rows = $forUpdate ? $this->db->fetchAllAssociative('SELECT * FROM debt_participant WHERE debt_id=? ORDER BY created_at,id', [$id]) : json_decode((string) $row['participant_rows'], true, flags: JSON_THROW_ON_ERROR);
        $parts = array_map(static fn (array $p): DebtParticipant => new DebtParticipant((string) $p['id'], (string) $p['debt_id'], (string) $p['user_id'], new DateTimeImmutable((string) $p['created_at']), (bool) $p['is_deleted'], null === $p['actual_share_amount'] ? null : (int) $p['actual_share_amount']), $rows);

        /** @var list<array{user_id:string,amount:int}> $payerRows */
        $payerRows = $forUpdate
            ? $this->db->fetchAllAssociative('SELECT user_id, amount FROM debt_payers WHERE debt_id=? ORDER BY position', [$id])
            : json_decode($row['payer_rows'] ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $payers = [] === $payerRows ? null : array_column($payerRows, 'amount', 'user_id');

        /** @var array{method:string,values:array<string,int>}|null $split */
        $split = null === $row['split'] ? null : json_decode((string) $row['split'], true, flags: JSON_THROW_ON_ERROR);

        return new Debt((string) $row['id'], (string) $row['title'], null === $row['description'] ? null : (string) $row['description'], new Money((int) $row['total_amount'], $row['currency'], $row['manual_rate'], $row['rate_currency']), (string) $row['payer_id'], (string) $row['created_by_id'], new DateTimeImmutable((string) $row['created_at']), $parts, (bool) $row['is_deleted'], (int) $row['version'], $split, $payers);
    }

    public function update(Debt $debt): void
    {
        $this->db->update('debt', ['payer_id' => $debt->payerId, 'title' => $debt->title, 'description' => $debt->description, 'currency' => $debt->totalAmount->currency, 'manual_rate' => $debt->totalAmount->manualRate, 'rate_currency' => $debt->totalAmount->rateCurrency, 'total_amount' => $debt->totalAmount->minorUnits, 'is_deleted' => $debt->isDeleted, 'version' => $debt->version, 'split' => null === $debt->split ? null : json_encode($debt->split, JSON_THROW_ON_ERROR)], ['id' => $debt->id], ['is_deleted' => 'boolean']);
        $known = array_column($this->db->fetchAllAssociative('SELECT id, is_deleted, actual_share_amount FROM debt_participant WHERE debt_id=?', [$debt->id]), null, 'id');
        DoctrineDebtPayers::save($this->db, $debt);
        foreach ($debt->participants as $p) {
            if (array_key_exists($p->id, $known)) {
                $previous = $known[$p->id];
                $actual = null === $previous['actual_share_amount'] ? null : (int) $previous['actual_share_amount'];
                if ((bool) $previous['is_deleted'] !== $p->isDeleted || $actual !== $p->actualShareAmount) {
                    $this->db->update('debt_participant', ['is_deleted' => $p->isDeleted, 'actual_share_amount' => $p->actualShareAmount], ['id' => $p->id], ['is_deleted' => 'boolean']);
                }
            } else {
                $this->db->insert('debt_participant', ['id' => $p->id, 'debt_id' => $p->debtId, 'user_id' => $p->userId, 'created_at' => $p->createdAt->format('Y-m-d H:i:sP'), 'is_deleted' => $p->isDeleted, 'actual_share_amount' => $p->actualShareAmount], ['is_deleted' => 'boolean']);
            }
        }
    }

    public function isCoParticipant(string $authorId, string $candidateId): bool
    {
        return false !== $this->db->fetchOne('SELECT 1 FROM debt d JOIN debt_participant candidate ON candidate.debt_id=d.id AND candidate.user_id=:candidate AND candidate.is_deleted=false WHERE NOT d.hidden_by_merge AND d.is_deleted=false AND (d.created_by_id=:author OR d.payer_id=:author OR EXISTS (SELECT 1 FROM debt_payers c WHERE c.debt_id=d.id AND c.user_id=:author) OR EXISTS (SELECT 1 FROM debt_participant own WHERE own.debt_id=d.id AND own.user_id=:author AND own.is_deleted=false)) LIMIT 1', ['candidate' => $candidateId, 'author' => $authorId]);
    }
}
