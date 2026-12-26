<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Http\Request;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ClaimGuestRequest
{
    public function __construct(
        #[SensitiveParameter]
        #[Assert\NotBlank]
        #[Assert\Length(max: 128)]
        public string $token = '',
    ) {
    }
}
