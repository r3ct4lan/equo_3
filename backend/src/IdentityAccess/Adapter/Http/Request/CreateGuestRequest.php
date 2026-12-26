<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Http\Request;

use Symfony\Component\Validator\Constraints as Assert;

final readonly class CreateGuestRequest
{
    public function __construct(#[Assert\NotBlank] public string $name = '')
    {
    }
}
