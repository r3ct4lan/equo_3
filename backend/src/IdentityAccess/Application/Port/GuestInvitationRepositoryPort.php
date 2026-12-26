<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Port;

use App\IdentityAccess\Application\Guests\GuestInvitation;
use DateTimeImmutable;

interface GuestInvitationRepositoryPort
{
    public function pending(string $guest, DateTimeImmutable $now): bool;

    public function issue(string $id, string $owner, string $guest, string $tokenHash, DateTimeImmutable $now, DateTimeImmutable $expires): void;

    public function revoke(string $guest, DateTimeImmutable $now): void;

    public function ownerForToken(string $tokenHash): ?string;

    public function lockByToken(string $tokenHash): ?GuestInvitation;

    public function lockClaim(string $owner, string $guest, string $claimId): ?GuestInvitation;

    public function claim(string $id, string $candidate, string $verificationHash, DateTimeImmutable $now): void;

    public function recordFailure(string $id, ?DateTimeImmutable $revokedAt): void;

    public function shareExpense(string $guest, string $candidate): bool;

    public function complete(string $id, string $guest, string $candidate, DateTimeImmutable $now): void;
}
