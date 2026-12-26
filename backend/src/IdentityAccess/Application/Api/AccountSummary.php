<?php

declare(strict_types=1);

namespace App\IdentityAccess\Application\Api;

final readonly class AccountSummary
{
    public function __construct(
        public string $id,
        public string $name,
        public bool $isActive,
        public string $currency = 'EUR',
        public ?string $guestOwnerId = null,
    ) {
    }

    /** @return array{id: string, name: string, isActive: bool, isGuest?: true} */
    public function brief(): array
    {
        $view = ['id' => $this->id, 'name' => $this->name, 'isActive' => $this->isActive];
        if (null !== $this->guestOwnerId) {
            $view['isGuest'] = true;
        }

        return $view;
    }

    public function canJoinDebtBy(string $authorId): bool
    {
        return null === $this->guestOwnerId || $authorId === $this->guestOwnerId;
    }
}
