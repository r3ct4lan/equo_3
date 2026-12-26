<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Guests;

use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use DateTimeImmutable;

/** An invitation accepts exactly one claim, so its private UUID also identifies that claim. */
final readonly class GuestInvitation
{
    public const int ATTEMPT_LIMIT = 5;

    public function __construct(
        public string $id,
        public string $ownerId,
        public string $guestId,
        public DateTimeImmutable $expiresAt,
        public ?string $claimantId,
        public ?string $verificationHash,
        public int $failedAttempts,
        public bool $revoked,
        public bool $confirmed,
    ) {
    }

    public function requireOpen(DateTimeImmutable $now): void
    {
        if ($this->revoked) {
            throw new ApplicationFailure(ApplicationFailureCode::TokenInvalidated);
        }
        if ($this->confirmed) {
            throw new ApplicationFailure(ApplicationFailureCode::TokenUsed);
        }
        if ($this->expiresAt <= $now) {
            throw new ApplicationFailure(ApplicationFailureCode::TokenExpired);
        }
    }
}
