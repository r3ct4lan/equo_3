<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Persistence\Doctrine;

use App\IdentityAccess\Application\Guests\GuestInvitation;
use App\IdentityAccess\Application\Port\GuestInvitationRepositoryPort;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class DoctrineGuestInvitations implements GuestInvitationRepositoryPort
{
    public function __construct(private Connection $db)
    {
    }

    public function pending(string $guest, DateTimeImmutable $now): bool
    {
        return false !== $this->db->fetchOne(<<<'SQL'
            SELECT 1 FROM guest_invitation WHERE guest_id = ? AND claimed_at IS NOT NULL
                AND revoked_at IS NULL AND confirmed_at IS NULL AND expires_at > ?
            SQL, [$guest, $now->format(DATE_ATOM)]);
    }

    public function issue(string $id, string $owner, string $guest, string $tokenHash, DateTimeImmutable $now, DateTimeImmutable $expires): void
    {
        $this->db->insert('guest_invitation', [
            'id' => $id, 'owner_id' => $owner, 'guest_id' => $guest, 'token_hash' => $tokenHash,
            'created_at' => $now->format(DATE_ATOM), 'expires_at' => $expires->format(DATE_ATOM),
        ]);
    }

    public function revoke(string $guest, DateTimeImmutable $now): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE guest_invitation SET revoked_at = ?, verification_hash = NULL
            WHERE guest_id = ? AND revoked_at IS NULL AND confirmed_at IS NULL
            SQL, [$now->format(DATE_ATOM), $guest]);
    }

    public function revokeForAccount(string $account): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE guest_invitation SET revoked_at = CURRENT_TIMESTAMP, verification_hash = NULL
            WHERE (owner_id = ? OR claimant_id = ?) AND revoked_at IS NULL AND confirmed_at IS NULL
            SQL, [$account, $account]);
    }

    public function ownerForToken(string $tokenHash): ?string
    {
        $owner = $this->db->fetchOne('SELECT owner_id FROM guest_invitation WHERE token_hash = ?', [$tokenHash]);

        return is_string($owner) ? $owner : null;
    }

    public function lockByToken(string $tokenHash): ?GuestInvitation
    {
        return $this->hydrate($this->db->fetchAssociative(
            'SELECT * FROM guest_invitation WHERE token_hash = ? FOR UPDATE',
            [$tokenHash],
        ));
    }

    public function lockClaim(string $owner, string $guest, string $claimId): ?GuestInvitation
    {
        return $this->hydrate($this->db->fetchAssociative(<<<'SQL'
            SELECT * FROM guest_invitation WHERE id = ? AND owner_id = ? AND guest_id = ? AND claimed_at IS NOT NULL FOR UPDATE
            SQL, [$claimId, $owner, $guest]));
    }

    /** @param array<string,mixed>|false $row */
    private function hydrate(array|false $row): ?GuestInvitation
    {
        return false === $row ? null : new GuestInvitation(
            $row['id'], $row['owner_id'], $row['guest_id'], new DateTimeImmutable($row['expires_at']),
            $row['claimant_id'], $row['verification_hash'], (int) $row['failed_attempts'],
            null !== $row['revoked_at'], null !== $row['confirmed_at'],
        );
    }

    public function claim(string $id, string $candidate, string $verificationHash, DateTimeImmutable $now): void
    {
        $this->db->update('guest_invitation', [
            'claimant_id' => $candidate,
            'verification_hash' => $verificationHash,
            'claimed_at' => $now->format(DATE_ATOM),
        ], ['id' => $id]);
    }

    public function recordFailure(string $id, ?DateTimeImmutable $revokedAt): void
    {
        $this->db->executeStatement(<<<'SQL'
            UPDATE guest_invitation SET failed_attempts = failed_attempts + 1, revoked_at = :time,
                verification_hash = CASE WHEN CAST(:time AS timestamptz) IS NULL THEN verification_hash ELSE NULL END
            WHERE id = :id
            SQL, ['time' => $revokedAt?->format(DATE_ATOM), 'id' => $id]);
    }

    public function shareExpense(string $guest, string $candidate): bool
    {
        // Include former participants, payer-only contributions and historical settlement directions.
        return false !== $this->db->fetchOne(<<<'SQL'
            WITH roles AS (
                SELECT id AS debt_id, payer_id AS person FROM debt WHERE payer_id IN (:guest, :candidate)
                UNION ALL SELECT id, created_by_id FROM debt WHERE created_by_id IN (:guest, :candidate)
                UNION ALL SELECT debt_id, user_id FROM debt_payers WHERE user_id IN (:guest, :candidate)
                UNION ALL SELECT debt_id, user_id FROM debt_participant WHERE user_id IN (:guest, :candidate)
                UNION ALL SELECT COALESCE(debt_id, related_debt_id), sender_id FROM transfer WHERE sender_id IN (:guest, :candidate)
                UNION ALL SELECT COALESCE(debt_id, related_debt_id), receiver_id FROM transfer WHERE receiver_id IN (:guest, :candidate)
            )
            SELECT 1 FROM roles WHERE debt_id IS NOT NULL GROUP BY debt_id HAVING COUNT(DISTINCT person) = 2 LIMIT 1
            SQL, ['guest' => $guest, 'candidate' => $candidate]);
    }

    public function complete(string $id, string $guest, string $candidate, DateTimeImmutable $now): void
    {
        $this->db->executeStatement('UPDATE app_user SET merged_into_id = ?, is_active = false WHERE id = ?', [$candidate, $guest]);
        $this->db->update('guest_invitation', ['confirmed_at' => $now->format(DATE_ATOM), 'verification_hash' => null], ['id' => $id]);
    }
}
