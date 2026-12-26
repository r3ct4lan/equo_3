<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Port;

use DateTimeImmutable;

/**
 * @phpstan-type GuestView array{id: string, name: string, connectId: string, invitationExpiresAt: ?string, pending: null|array{claimId: string, candidateName: string, expiresAt: string}}
 */
interface GuestRepositoryPort
{
    public function add(string $id, string $owner, string $name, DateTimeImmutable $now): void;

    /** @return list<GuestView> */
    public function ownedBy(string $owner, DateTimeImmutable $now): array;
}
