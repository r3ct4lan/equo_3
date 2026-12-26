<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Persistence\Doctrine;

use App\IdentityAccess\Application\Port\GuestRepositoryPort;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class DoctrineGuestRepository implements GuestRepositoryPort
{
    public function __construct(private Connection $db)
    {
    }

    public function add(string $id, string $owner, string $name, DateTimeImmutable $now): void
    {
        $this->db->executeStatement(
            'INSERT INTO app_user (id, guest_owner_id, name, created_at, is_active) VALUES (?, ?, ?, ?, true)',
            [$id, $owner, $name, $now->format(DATE_ATOM)],
        );
    }

    public function ownedBy(string $owner, DateTimeImmutable $now): array
    {
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
            SELECT guest.id, guest.name, pair.id AS connect_id, invitation.id AS claim_id, candidate.name AS candidate_name,
                   to_char(invitation.expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS expires_at
            FROM app_user guest
            JOIN connect pair ON pair.first_user_id = LEAST(guest.guest_owner_id, guest.id)
                AND pair.second_user_id = GREATEST(guest.guest_owner_id, guest.id) AND NOT pair.hidden_by_merge
            LEFT JOIN guest_invitation invitation ON invitation.guest_id = guest.id AND invitation.owner_id = guest.guest_owner_id
                AND invitation.confirmed_at IS NULL AND invitation.revoked_at IS NULL AND invitation.expires_at > :now
            LEFT JOIN app_user candidate ON candidate.id = invitation.claimant_id
            WHERE guest.guest_owner_id = :owner AND guest.is_active AND guest.merged_into_id IS NULL
            ORDER BY guest.name, guest.id
            SQL, ['owner' => $owner, 'now' => $now->format(DATE_ATOM)]);

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'name' => $row['name'],
            'connectId' => $row['connect_id'],
            'invitationExpiresAt' => $row['expires_at'],
            'pending' => null === $row['candidate_name'] ? null : [
                'claimId' => $row['claim_id'],
                'candidateName' => $row['candidate_name'],
                'expiresAt' => $row['expires_at'],
            ],
        ], $rows);
    }
}
