<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Http\Request;

use SensitiveParameter;
use Symfony\Component\Validator\Constraints as Assert;

final readonly class ConfirmGuestRequest
{
    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $claimId = '',
        #[SensitiveParameter]
        #[Assert\NotBlank]
        #[Assert\Regex('/\A[0-9]{6}\z/')]
        public string $verificationCode = '',
    ) {
    }
}
