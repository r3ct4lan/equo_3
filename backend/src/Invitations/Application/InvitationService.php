<?php

declare(strict_types=1);

namespace App\Invitations\Application;

use App\Connects\Application\Api\ConnectAccess;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\Invitations\Application\Port\InvitationIdempotencyPort;
use App\Invitations\Application\Port\InvitationPoolPort;
use App\Invitations\Application\Port\InvitationRateLimitPort;
use App\Invitations\Application\Port\InvitationRepositoryPort;
use App\Invitations\Application\Port\InvitationRuntimePort;
use App\Invitations\Application\Port\InvitationTokenPort;
use App\Invitations\Domain\ConnectInvitation;
use DateTimeImmutable;
use DateTimeZone;

final readonly class InvitationService
{
    private const string ISSUE = 'connect_invitation.create';

    public function __construct(
        private InvitationRepositoryPort $repository,
        private InvitationRuntimePort $runtime,
        private InvitationTokenPort $tokens,
        private InvitationRateLimitPort $limits,
        private AccountAccess $accounts,
        private ConnectAccess $connects,
        private InvitationIdempotencyPort $idempotency,
        private InvitationPoolPort $pool,
    ) {
    }

    /** @return array{token: string, expiresAt: string, created: bool} */
    public function create(string $authorId, ?string $key = null): array
    {
        return $this->runtime->run(function () use ($authorId, $key): array {
            $author = $this->accounts->find($authorId, true);
            if (null === $author || !$author->isActive) {
                throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
            }
            $now = $this->runtime->now();
            $scope = 'user:'.$authorId;
            if (null === $key) {
                $existing = $this->repository->available($authorId, $now);
                if (null !== $existing) {
                    return $this->restore($existing, false);
                }
            } else {
                $stored = $this->idempotency->begin($scope, self::ISSUE, $key, '{}', $now);
                if (null !== $stored) {
                    $id = $stored['body']['invitationId'] ?? null;
                    $existing = is_string($id) ? $this->repository->find($id) : null;
                    if (null === $existing || $existing->createdById !== $authorId || !$existing->isAvailable($now)) {
                        throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
                    }

                    return $this->restore($existing, true);
                }
            }

            $this->pool->makeRoom($authorId, $now);
            $id = $this->runtime->newId();
            $token = $this->tokens->issue($id);
            $expiresAt = $now->modify('+7 days');
            $this->repository->save(new ConnectInvitation($id, $authorId, $this->tokens->digest($token), $now, $expiresAt));
            if (null !== $key) {
                $this->idempotency->complete($scope, self::ISSUE, $key, 200, ['invitationId' => $id], $authorId);
            }

            return ['token' => $token, 'expiresAt' => self::date($expiresAt), 'created' => true];
        });
    }

    /** @return array{token: string, expiresAt: string, created: bool} */
    private function restore(ConnectInvitation $invitation, bool $created): array
    {
        return [
            'token' => $this->tokens->reproduce($invitation->id, $invitation->tokenHash),
            'expiresAt' => self::date($invitation->expiresAt),
            'created' => $created,
        ];
    }

    /** @return array{inviter: array{id: string, name: string}, expiresAt: string, canAccept: bool} */
    public function preview(string $token): array
    {
        $i = $this->validated($token);
        if (null !== $i->usedAt) {
            throw new ApplicationFailure(ApplicationFailureCode::TokenUsed);
        }
        if (!$i->isAvailable($this->runtime->now())) {
            throw new ApplicationFailure(ApplicationFailureCode::TokenExpired);
        }
        $author = $this->accounts->find($i->createdById);
        if (null === $author) {
            throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
        }

        return ['inviter' => ['id' => $author->id, 'name' => $author->name], 'expiresAt' => self::date($i->expiresAt), 'canAccept' => $author->isActive];
    }

    /** @return array{view: array<string, mixed>, created: bool, outcome: 'created'|'already_connected'|'confirmed'} */
    public function accept(string $token, string $acceptorId, string $ip): array
    {
        $id = $this->tokens->verify($token);
        $retry = $this->limits->retryAfter($ip, $id);
        if (null !== $retry) {
            throw new ApplicationFailure(ApplicationFailureCode::RateLimitExceeded, $retry);
        }
        $snapshot = $this->validated($token);

        return $this->runtime->run(function () use ($snapshot, $token, $acceptorId): array {
            $ids = array_unique([$snapshot->createdById, $acceptorId]);
            sort($ids, SORT_STRING);
            $active = true;
            foreach ($ids as $id) {
                $account = $this->accounts->find($id, true);
                $active = $active && null !== $account && $account->isActive;
            }
            $i = $this->validated($token, true);
            if (null !== $i->usedAt && $i->acceptedById !== $acceptorId) {
                throw new ApplicationFailure(ApplicationFailureCode::TokenUsed);
            }
            if ($i->createdById === $acceptorId) {
                throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
            }
            if (!$active) {
                throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
            }
            if (null !== $i->usedAt) {
                $result = $this->connects->getOrCreate($i->createdById, $acceptorId, $acceptorId);
                $result['outcome'] = 'confirmed';

                return $result;
            }
            $now = $this->runtime->now();
            if (!$i->isAvailable($now)) {
                throw new ApplicationFailure(ApplicationFailureCode::TokenExpired);
            }
            $result = $this->connects->getOrCreate($i->createdById, $acceptorId, $acceptorId);
            $result['outcome'] = $result['created'] ? 'created' : 'already_connected';
            $i->accept($acceptorId, $now);
            $this->repository->save($i);

            return $result;
        });
    }

    private function validated(string $token, bool $forUpdate = false): ConnectInvitation
    {
        $id = $this->tokens->verify($token);
        $i = null === $id ? null : $this->repository->find($id, $forUpdate);
        if (null === $i || !hash_equals($i->tokenHash, $this->tokens->digest($token))) {
            throw new ApplicationFailure(ApplicationFailureCode::ResourceNotFound);
        }

        return $i;
    }

    private static function date(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
