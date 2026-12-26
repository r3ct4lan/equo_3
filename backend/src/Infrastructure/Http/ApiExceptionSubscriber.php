<?php

declare(strict_types=1);

namespace App\Infrastructure\Http;

use App\IdentityAccess\Application\Api\Error\ApplicationFailure;
use App\IdentityAccess\Application\Api\Error\ApplicationFailureCode;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Serializer\Exception\ExtraAttributesException;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\UnexpectedPropertyException;
use Symfony\Component\Uid\Ulid;
use Symfony\Component\Validator\Exception\ValidationFailedException;
use Throwable;

final readonly class ApiExceptionSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private ApiJsonResponder $responder,
        private ValidationViolationNormalizer $violationNormalizer,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => ['onKernelException', 64]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $request = $event->getRequest();

        if ('/api/' !== substr($request->getPathInfo(), 0, 5)) {
            return;
        }

        $exception = $event->getThrowable();
        $requestId = $request->attributes->get(RequestIdSubscriber::ATTRIBUTE);

        if (!is_string($requestId)) {
            $requestId = (string) new Ulid();
            $request->attributes->set(RequestIdSubscriber::ATTRIBUTE, $requestId);
        }

        $definition = $this->classify($exception);

        if (Response::HTTP_INTERNAL_SERVER_ERROR === $definition['status']) {
            $this->logger->error('Unhandled API exception.', [
                'requestId' => $requestId,
                'exceptionClass' => $exception::class,
            ]);
        }

        $error = [
            'code' => $definition['code'],
            'message' => $definition['message'],
        ];

        if (null !== $definition['details']) {
            $error['details'] = $definition['details'];
        }

        $error['requestId'] = $requestId;
        $headers = $exception instanceof HttpExceptionInterface ? $exception->getHeaders() : [];

        if ($exception instanceof ApplicationFailure && null !== $exception->retryAfter) {
            $headers['Retry-After'] = (string) $exception->retryAfter;
        }

        $event->setResponse($this->responder->respond(
            ['error' => $error],
            $definition['status'],
            $headers,
        ));
    }

    /** @return array{status: int, code: string, message: string, details: array<string, mixed>|null} */
    private function classify(Throwable $exception): array
    {
        if ($exception instanceof \App\Currency\Application\Api\MarketUnavailable) {
            return $this->definition(503, 'EXCHANGE_RATE_UNAVAILABLE', 'Currency data is temporarily unavailable.');
        }

        if ($exception instanceof ApplicationFailure) {
            return match ($exception->failureCode) {
                ApplicationFailureCode::InvalidRequest => $this->definition(Response::HTTP_BAD_REQUEST, 'INVALID_REQUEST', 'Request is invalid.'),
                ApplicationFailureCode::IdempotencyKeyRequired => $this->definition(Response::HTTP_BAD_REQUEST, 'IDEMPOTENCY_KEY_REQUIRED', 'Idempotency-Key header is required.'),
                ApplicationFailureCode::EmailAlreadyExists => $this->definition(Response::HTTP_CONFLICT, 'EMAIL_ALREADY_EXISTS', 'Email is already registered.'),
                ApplicationFailureCode::EmailAlreadyInUse => $this->definition(Response::HTTP_CONFLICT, 'EMAIL_ALREADY_IN_USE', 'Email is already in use.'),
                ApplicationFailureCode::IdempotencyKeyReused => $this->definition(Response::HTTP_CONFLICT, 'IDEMPOTENCY_KEY_REUSED', 'Idempotency-Key was already used for another request.'),
                ApplicationFailureCode::PasswordPolicyViolation => $this->definition(Response::HTTP_UNPROCESSABLE_ENTITY, 'PASSWORD_POLICY_VIOLATION', 'Password does not satisfy the required policy.'),
                ApplicationFailureCode::PasswordUnchanged => $this->definition(Response::HTTP_UNPROCESSABLE_ENTITY, 'PASSWORD_UNCHANGED', 'Choose a different password.'),
                ApplicationFailureCode::InvalidToken => $this->definition(Response::HTTP_BAD_REQUEST, 'INVALID_TOKEN', 'Token is invalid.'),
                ApplicationFailureCode::TokenExpired => $this->definition(Response::HTTP_GONE, 'TOKEN_EXPIRED', 'Token has expired.'),
                ApplicationFailureCode::TokenUsed => $this->definition(Response::HTTP_GONE, 'TOKEN_USED', 'Token has already been used.'),
                ApplicationFailureCode::TokenInvalidated => $this->definition(Response::HTTP_GONE, 'TOKEN_INVALIDATED', 'Token has been invalidated.'),
                ApplicationFailureCode::RateLimitExceeded => $this->definition(Response::HTTP_TOO_MANY_REQUESTS, 'RATE_LIMIT_EXCEEDED', 'Rate limit exceeded.'),
                ApplicationFailureCode::InvalidCredentials => $this->definition(Response::HTTP_UNAUTHORIZED, 'INVALID_CREDENTIALS', 'Email or password is incorrect.'),
                ApplicationFailureCode::TelegramAuthenticationFailed => $this->definition(Response::HTTP_UNAUTHORIZED, 'TELEGRAM_AUTHENTICATION_FAILED', 'Telegram sign-in could not be verified.'),
                ApplicationFailureCode::CredentialConflict => $this->definition(Response::HTTP_CONFLICT, 'CREDENTIAL_CONFLICT', 'Sign-in methods changed. Start the request again.'),
                ApplicationFailureCode::GuestConflict => $this->definition(409, 'GUEST_CONFLICT', 'This guest and account have overlapping records.'),
                ApplicationFailureCode::GuestClaimPending => $this->definition(409, 'GUEST_CLAIM_PENDING', 'Review or revoke the pending claim first.'),
                ApplicationFailureCode::MergeBusy => $this->definition(Response::HTTP_CONFLICT, 'MERGE_BUSY', 'The accounts are being updated. Try again.'),
                ApplicationFailureCode::TelegramUnavailable => $this->definition(Response::HTTP_SERVICE_UNAVAILABLE, 'TELEGRAM_UNAVAILABLE', 'Telegram sign-in is unavailable.'),
                ApplicationFailureCode::AccountInactive => $this->definition(Response::HTTP_FORBIDDEN, 'ACCOUNT_INACTIVE', 'Account is inactive.'),
                ApplicationFailureCode::AuthenticationRequired => $this->definition(Response::HTTP_UNAUTHORIZED, 'AUTHENTICATION_REQUIRED', 'Authentication is required.'),
                ApplicationFailureCode::InvalidRefreshToken => $this->definition(Response::HTTP_UNAUTHORIZED, 'INVALID_REFRESH_TOKEN', 'Refresh token is invalid.'),
                ApplicationFailureCode::DebtNotAvailable => $this->definition(404, 'DEBT_NOT_AVAILABLE', 'This debt is no longer available.'),
                ApplicationFailureCode::TransferNotAvailable => $this->definition(404, 'TRANSFER_NOT_AVAILABLE', 'This transfer is no longer available.'),
                ApplicationFailureCode::InvalidParticipant => $this->definition(422, 'INVALID_PARTICIPANT', 'A selected user cannot participate in this debt.'),
                ApplicationFailureCode::ResourceNotFound => $this->definition(Response::HTTP_NOT_FOUND, 'RESOURCE_NOT_FOUND', 'Resource was not found.'),
                ApplicationFailureCode::InactiveUser => $this->definition(Response::HTTP_CONFLICT, 'INACTIVE_USER', 'Both users must be active.'),
                ApplicationFailureCode::ValidationError => $this->definition(Response::HTTP_UNPROCESSABLE_ENTITY, 'VALIDATION_ERROR', 'Request validation failed.'),
                ApplicationFailureCode::DebtFrozen => $this->definition(409, 'DEBT_FROZEN', 'This debt is frozen.'),
                ApplicationFailureCode::DebtDeleted => $this->definition(409, 'DEBT_DELETED', 'This debt has been removed.'),
                ApplicationFailureCode::AutomaticTransferImmutable => $this->definition(403, 'AUTOMATIC_TRANSFER_IMMUTABLE', 'Automatic debt shares can only be changed through the debt.'),
                ApplicationFailureCode::TransferFrozen => $this->definition(409, 'TRANSFER_FROZEN', 'This transfer is frozen.'),
                ApplicationFailureCode::TransferDeleted => $this->definition(409, 'TRANSFER_DELETED', 'This transfer has been removed.'),
                ApplicationFailureCode::VersionConflict => [...$this->definition(409, 'VERSION_CONFLICT', 'The resource was changed by another request.'), 'details' => $exception->details],
                ApplicationFailureCode::PreconditionRequired => $this->definition(428, 'PRECONDITION_REQUIRED', 'If-Match header is required.'),
                ApplicationFailureCode::Forbidden => $this->definition(Response::HTTP_FORBIDDEN, 'FORBIDDEN', 'Operation is forbidden.'),
            };
        }

        if ($validationException = $this->find($exception, ValidationFailedException::class)) {
            return [
                'status' => Response::HTTP_UNPROCESSABLE_ENTITY,
                'code' => 'VALIDATION_ERROR',
                'message' => 'Request validation failed.',
                'details' => ['violations' => $this->violationNormalizer->normalize($validationException)],
            ];
        }

        if ($this->find($exception, ExtraAttributesException::class)
            || $this->find($exception, UnexpectedPropertyException::class)) {
            return $this->definition(Response::HTTP_BAD_REQUEST, 'INVALID_REQUEST', 'Request contains unsupported fields.');
        }

        if ($this->find($exception, NotEncodableValueException::class)) {
            return $this->definition(Response::HTTP_BAD_REQUEST, 'INVALID_JSON', 'Request body must contain valid JSON.');
        }

        if ($exception instanceof HttpExceptionInterface) {
            return match ($exception->getStatusCode()) {
                Response::HTTP_BAD_REQUEST => $this->definition(Response::HTTP_BAD_REQUEST, 'INVALID_REQUEST', 'Request is invalid.'),
                Response::HTTP_UNAUTHORIZED => $this->definition(Response::HTTP_UNAUTHORIZED, 'AUTHENTICATION_REQUIRED', 'Authentication is required.'),
                Response::HTTP_FORBIDDEN => $this->definition(Response::HTTP_FORBIDDEN, 'FORBIDDEN', 'Operation is forbidden.'),
                Response::HTTP_NOT_FOUND => $this->definition(Response::HTTP_NOT_FOUND, 'RESOURCE_NOT_FOUND', 'Resource was not found.'),
                Response::HTTP_METHOD_NOT_ALLOWED => $this->definition(Response::HTTP_METHOD_NOT_ALLOWED, 'METHOD_NOT_ALLOWED', 'HTTP method is not allowed for this resource.'),
                Response::HTTP_UNSUPPORTED_MEDIA_TYPE => $this->definition(Response::HTTP_UNSUPPORTED_MEDIA_TYPE, 'UNSUPPORTED_MEDIA_TYPE', 'Content-Type must be application/json.'),
                Response::HTTP_UNPROCESSABLE_ENTITY => $this->definition(Response::HTTP_UNPROCESSABLE_ENTITY, 'VALIDATION_ERROR', 'Request validation failed.'),
                Response::HTTP_PRECONDITION_REQUIRED => $this->definition(Response::HTTP_PRECONDITION_REQUIRED, 'PRECONDITION_REQUIRED', 'If-Match header is required.'),
                Response::HTTP_TOO_MANY_REQUESTS => $this->definition(Response::HTTP_TOO_MANY_REQUESTS, 'RATE_LIMIT_EXCEEDED', 'Rate limit exceeded.'),
                default => $this->definition(Response::HTTP_INTERNAL_SERVER_ERROR, 'INTERNAL_SERVER_ERROR', 'An unexpected error occurred.'),
            };
        }

        return $this->definition(Response::HTTP_INTERNAL_SERVER_ERROR, 'INTERNAL_SERVER_ERROR', 'An unexpected error occurred.');
    }

    /** @return array{status: int, code: string, message: string, details: null} */
    private function definition(int $status, string $code, string $message): array
    {
        return [
            'status' => $status,
            'code' => $code,
            'message' => $message,
            'details' => null,
        ];
    }

    /** @template T of Throwable
     * @param class-string<T> $class
     *
     * @return T|null
     */
    private function find(Throwable $exception, string $class): ?Throwable
    {
        do {
            if ($exception instanceof $class) {
                return $exception;
            }
        } while ($exception = $exception->getPrevious());

        return null;
    }
}
