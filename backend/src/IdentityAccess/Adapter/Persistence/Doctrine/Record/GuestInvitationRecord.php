<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Persistence\Doctrine\Record;

use DateTimeImmutable;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'guest_invitation')]
#[ORM\UniqueConstraint(name: 'uniq_guest_invitation_token', columns: ['token_hash'])]
#[ORM\UniqueConstraint(name: 'uniq_guest_invitation_open', columns: ['guest_id'], options: ['where' => '((revoked_at IS NULL) AND (confirmed_at IS NULL))'])]
#[ORM\Index(name: 'idx_guest_invitation_owner', columns: ['owner_id'])]
#[ORM\Index(name: 'idx_guest_invitation_claimant', columns: ['claimant_id'])]
class GuestInvitationRecord
{
    public function __construct(
        #[ORM\Id] #[ORM\Column(type: Types::GUID)] private string $id,
        #[ORM\Column(type: Types::GUID)] private string $guestId,
        #[ORM\Column(type: Types::GUID)] private string $ownerId,
        #[ORM\Column(type: Types::TEXT)] private string $tokenHash,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)] private DateTimeImmutable $createdAt,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)] private DateTimeImmutable $expiresAt,
        #[ORM\Column(type: Types::GUID, nullable: true)] private ?string $claimantId = null,
        #[ORM\Column(type: Types::TEXT, nullable: true)] private ?string $verificationHash = null,
        #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])] private int $failedAttempts = 0,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $claimedAt = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $revokedAt = null,
        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)] private ?DateTimeImmutable $confirmedAt = null,
    ) {
    }
}
