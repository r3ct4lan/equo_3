<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use App\Invitations\Application\Port\InvitationPoolPort;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class DoctrineInvitationPool implements InvitationPoolPort
{
    public function __construct(private Connection $connection)
    {
    }

    public function makeRoom(string $authorId, DateTimeImmutable $now): void
    {
        $this->trim($authorId, $now, self::LIMIT - 1);
    }

    /** The caller holds the author's account lock or the merge footprint lock. */
    public function trim(string $authorId, DateTimeImmutable $now, int $keep = self::LIMIT): void
    {
        $this->connection->executeStatement(<<<'SQL'
            DELETE FROM connect_invitation WHERE id IN (
                SELECT id FROM connect_invitation
                WHERE created_by_id = :author AND used_at IS NULL AND expires_at > :now
                ORDER BY created_at DESC, issued_order DESC, id DESC
                OFFSET :keep
            )
            SQL, ['author' => $authorId, 'now' => $now->format('Y-m-d H:i:s.uP'), 'keep' => $keep]);
    }
}
