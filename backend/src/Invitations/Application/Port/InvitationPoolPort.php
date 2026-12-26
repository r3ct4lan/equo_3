<?php

declare(strict_types=1);

namespace App\Invitations\Application\Port;

use DateTimeImmutable;

interface InvitationPoolPort
{
    public const int LIMIT = 10;

    public function makeRoom(string $authorId, DateTimeImmutable $now): void;
}
