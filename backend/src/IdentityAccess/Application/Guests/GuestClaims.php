<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Guests;

use App\Connects\Application\Api\ConnectAccess;
use App\Debts\Application\Api\AccountExpenseMerge;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\IdentityAccess\Application\Port\AccountMergeExecutionPort;
use App\IdentityAccess\Application\Port\AccountMergeLedgerPort;
use App\IdentityAccess\Application\Port\ActionTokenCodecPort;
use App\IdentityAccess\Application\Port\ClockPort;
use App\IdentityAccess\Application\Port\GuestInvitationRepositoryPort;
use App\IdentityAccess\Application\Port\RequestFingerprintPort;
use App\IdentityAccess\Application\Port\TransactionPort;
use App\IdentityAccess\Application\Port\UuidPort;
use SensitiveParameter;

final readonly class GuestClaims
{
    public function __construct(
        private GuestInvitationRepositoryPort $invitations,
        private AccountAccess $accounts,
        private ActionTokenCodecPort $tokens,
        private RequestFingerprintPort $fingerprint,
        private ClockPort $clock,
        private UuidPort $uuid,
        private TransactionPort $transaction,
        private AccountMergeExecutionPort $merge,
        private ConnectAccess $connects,
        private AccountExpenseMerge $expenses,
        private AccountMergeLedgerPort $ledger,
    ) {
    }

    /** @return array{token: string, expiresAt: string} */
    public function issue(string $owner, string $guest): array
    {
        return $this->transaction->run(function () use ($owner, $guest): array {
            $this->lockOwner($owner, $guest);
            $now = $this->clock->now();
            if ($this->invitations->pending($guest, $now)) {
                throw new ApplicationFailure(ApplicationFailureCode::GuestClaimPending);
            }

            $this->invitations->revoke($guest, $now);
            $expires = $now->modify('+24 hours');
            $token = $this->tokens->issue();
            $this->invitations->issue($this->uuid->generate(), $owner, $guest, $token->tokenHash, $now, $expires);

            return ['token' => $token->publicToken, 'expiresAt' => $expires->format('Y-m-d\TH:i:s\Z')];
        });
    }

    public function revoke(string $owner, string $guest): void
    {
        $this->transaction->run(function () use ($owner, $guest): void {
            $this->lockOwner($owner, $guest);
            $this->invitations->revoke($guest, $this->clock->now());
        });
    }

    /** @return array{claimId: string, verificationCode: string, expiresAt: string} */
    public function claim(string $candidate, #[SensitiveParameter] string $token): array
    {
        $digest = $this->tokens->digest($token) ?? throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);

        return $this->transaction->run(function () use ($candidate, $digest): array {
            $owner = $this->invitations->ownerForToken($digest) ?? throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
            // Always lock both accounts in UUID order before the invitation. Deactivation locks the account first, too.
            $actors = [$owner, $candidate];
            sort($actors, SORT_STRING);
            $active = true;
            foreach ($actors as $id) {
                $account = $this->accounts->find($id, true);
                $active = $active && null !== $account && $account->isActive && null === $account->guestOwnerId;
            }
            $invitation = $this->invitations->lockByToken($digest) ?? throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
            $now = $this->clock->now();
            $invitation->requireOpen($now);
            if (null !== $invitation->claimantId) {
                throw new ApplicationFailure(ApplicationFailureCode::TokenUsed);
            }
            if ($owner === $candidate) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
            if (!$active) {
                throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
            }
            $this->requireGuest($owner, $invitation->guestId);

            $code = sprintf('%06d', random_int(0, 999999));
            $proof = $this->fingerprint->create(self::proof($invitation->id, $code));
            $this->invitations->claim($invitation->id, $candidate, $proof, $now);

            return [
                'claimId' => $invitation->id,
                'verificationCode' => $code,
                'expiresAt' => $invitation->expiresAt->format('Y-m-d\TH:i:s\Z'),
            ];
        });
    }

    public function confirm(string $owner, string $guest, string $claimId, #[SensitiveParameter] string $code): void
    {
        $failure = $this->transaction->run(function () use ($owner, $guest, $claimId, $code): ?ApplicationFailureCode {
            $this->lockOwner($owner, $guest);
            $invitation = $this->invitations->lockClaim($owner, $guest, $claimId)
                ?? throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
            $now = $this->clock->now();
            $invitation->requireOpen($now);
            $candidate = $invitation->claimantId;
            if (null === $candidate || null === $invitation->verificationHash) {
                throw new ApplicationFailure(ApplicationFailureCode::TokenInvalidated);
            }
            if (!$this->fingerprint->matches($invitation->verificationHash, self::proof($claimId, $code))) {
                // Return the error after commit so concurrent failures count towards the same limit.
                $exhausted = $invitation->failedAttempts + 1 >= GuestInvitation::ATTEMPT_LIMIT;
                $this->invitations->recordFailure($claimId, $exhausted ? $now : null);

                return $exhausted ? ApplicationFailureCode::TokenInvalidated : ApplicationFailureCode::ValidationError;
            }

            $this->merge->lockFootprint($candidate, $guest);
            $this->requireGuest($owner, $guest);
            $account = $this->accounts->find($candidate);
            if (null === $account || !$account->isActive || null !== $account->guestOwnerId) {
                throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
            }
            $now = $this->clock->now();
            $invitation->requireOpen($now);
            if ($this->connects->exists($candidate, $guest) || $this->invitations->shareExpense($guest, $candidate)) {
                throw new ApplicationFailure(ApplicationFailureCode::GuestConflict);
            }

            // No shared expense or pair means a one-to-one substitution. Keep existing directions:
            // reallocating after the UUID change could swap creditors when amounts tie.
            $this->expenses->apply($candidate, $guest);
            $this->ledger->apply($candidate, $guest, $now);
            $this->invitations->complete($claimId, $guest, $candidate, $now);

            return null;
        });

        if (null !== $failure) {
            throw new ApplicationFailure($failure);
        }
    }

    private static function proof(string $claimId, #[SensitiveParameter] string $code): string
    {
        return 'guest-claim:'.$claimId.':'.$code;
    }

    private function lockOwner(string $owner, string $guest): void
    {
        $actor = $this->accounts->find($owner, true);
        if (null === $actor || !$actor->isActive || null !== $actor->guestOwnerId) {
            throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
        }
        $this->requireGuest($owner, $guest);
    }

    private function requireGuest(string $owner, string $guest): void
    {
        $person = $this->accounts->find($guest);
        if (null === $person || !$person->isActive || $person->guestOwnerId !== $owner) {
            throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
        }
    }
}
