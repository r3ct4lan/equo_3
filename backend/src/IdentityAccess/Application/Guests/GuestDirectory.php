<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Guests;

use App\Connects\Application\Api\ConnectAccess;
use App\IdentityAccess\Application\Api\AccountAccess;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\IdentityAccess\Application\Port\ClockPort;
use App\IdentityAccess\Application\Port\GuestRepositoryPort;
use App\IdentityAccess\Application\Port\IdempotencyPort;
use App\IdentityAccess\Application\Port\TransactionPort;
use App\IdentityAccess\Application\Port\UuidPort;

/** @phpstan-import-type GuestView from GuestRepositoryPort */
final readonly class GuestDirectory
{
    public function __construct(
        private GuestRepositoryPort $guests,
        private ConnectAccess $connects,
        private AccountAccess $accounts,
        private IdempotencyPort $idempotency,
        private ClockPort $clock,
        private UuidPort $uuid,
        private TransactionPort $transaction,
    ) {
    }

    /** @return list<GuestView> */
    public function ownedBy(string $owner): array
    {
        return $this->guests->ownedBy($owner, $this->clock->now());
    }

    /** @return array<string, mixed> */
    public function create(string $owner, string $name, string $key): array
    {
        $name = mb_trim($name);
        if ('' === $name || mb_strlen($name) > 100 || str_contains($name, "\0")) {
            throw new ApplicationFailure(ApplicationFailureCode::ValidationError);
        }

        return $this->transaction->run(function () use ($owner, $name, $key): array {
            $scope = 'user:'.$owner;
            $now = $this->clock->now();
            $stored = $this->idempotency->begin($scope, 'guest.create', $key, json_encode(['name' => $name], JSON_THROW_ON_ERROR), $now);
            $actor = $this->accounts->find($owner, true);
            if (null === $actor || !$actor->isActive || null !== $actor->guestOwnerId) {
                throw new ApplicationFailure(ApplicationFailureCode::InactiveUser);
            }
            if (null !== $stored) {
                return $stored->body;
            }

            $id = $this->uuid->generate();
            $this->guests->add($id, $owner, $name, $now);
            $guest = [
                'id' => $id,
                'name' => $name,
                'connectId' => $this->connects->ensurePair($owner, $id),
                'invitationExpiresAt' => null,
                'pending' => null,
            ];
            $this->idempotency->complete($scope, 'guest.create', $key, 201, $guest, $owner);

            return $guest;
        });
    }
}
