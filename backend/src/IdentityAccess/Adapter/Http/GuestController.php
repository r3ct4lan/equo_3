<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Http;

use App\IdentityAccess\Adapter\Http\Request\CreateGuestRequest;
use App\IdentityAccess\Adapter\Security\AuthenticatedUser;
use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use App\IdentityAccess\Application\Guests\GuestDirectory;
use App\IdentityAccess\Application\Port\ClockPort;
use App\IdentityAccess\Application\Port\CredentialRepositoryPort;
use App\Infrastructure\Application\Api\RequestLimiter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapRequestPayload;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;

#[Route('/api/v1')]
final readonly class GuestController
{
    public function __construct(
        private GuestDirectory $guests,
        private Security $security,
        private CredentialRepositoryPort $credentials,
        private ClockPort $clock,
        private RequestLimiter $limiter,
    ) {
    }

    #[Route('/guests', name: 'api_v1_guests', methods: ['GET'])]
    public function index(): JsonResponse
    {
        return new JsonResponse(['items' => $this->guests->ownedBy($this->actor())]);
    }

    #[Route('/guests', name: 'api_v1_guest_create', methods: ['POST'])]
    public function create(Request $request, #[MapRequestPayload(acceptFormat: 'json')] CreateGuestRequest $input): JsonResponse
    {
        $owner = $this->actor('create');
        $key = $request->headers->get('Idempotency-Key');
        if (null === $key || '' === trim($key)) {
            throw new ApplicationFailure(ApplicationFailureCode::IdempotencyKeyRequired);
        }
        if (!Uuid::isValid($key)) {
            throw new ApplicationFailure(ApplicationFailureCode::InvalidRequest);
        }

        return new JsonResponse($this->guests->create($owner, $input->name, $key), 201);
    }

    private function actor(?string $operation = null): string
    {
        $user = $this->security->getUser();
        if (!$user instanceof AuthenticatedUser || null === $user->sessionId
            || !$this->credentials->activeSession($user->getUserIdentifier(), $user->sessionId, $this->clock->now())) {
            throw new ApplicationFailure(ApplicationFailureCode::AuthenticationRequired);
        }
        $id = $user->getUserIdentifier();
        if (null !== $operation) {
            $retryAfter = $this->limiter->consume(['guest:'.$operation.':user:'.$id => 15]);
            if (null !== $retryAfter) {
                throw new ApplicationFailure(ApplicationFailureCode::RateLimitExceeded, $retryAfter);
            }
        }

        return $id;
    }
}
