<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Security;

use App\IdentityAccess\Application\CurrentUser\GetCurrentUser;
use App\IdentityAccess\Application\Port\AccessTokenVerifierPort;
use App\IdentityAccess\Application\Port\SessionAccessPolicyPort;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class BearerAccessTokenAuthenticator extends AbstractAuthenticator
{
    private const string PROTECTED_PATH = '/api/v1/me';

    public function __construct(
        private AccessTokenVerifierPort $accessTokenVerifier,
        private GetCurrentUser $getCurrentUser,
        private AuthenticationEntryPointInterface $entryPoint,
        private SessionAccessPolicyPort $sessionAccess,
    ) {
    }

    public function supports(Request $request): bool
    {
        $path = $request->getPathInfo();

        return in_array($path, [self::PROTECTED_PATH, '/api/v1/me/locale', '/api/v1/me/currency', '/api/v1/debt-people', '/api/v1/auth/logout-all', '/api/v1/account/password-change', '/api/v1/account/email-change-requests', '/api/v1/account/deactivate'], true)
            || 1 === preg_match('~^/api/v1/(?:currencies|connects|guests|guest-invitations|debts|transfers|account/credentials)(?:/|$)~D', $path)
            || ('POST' === $request->getMethod() && ('/api/v1/connect-invitations' === $path || 1 === preg_match('~^/api/v1/connect-invitations/[^/]+/accept$~D', $path)));
    }

    public function authenticate(Request $request): Passport
    {
        $accessToken = $this->accessToken($request);
        $verified = $this->accessTokenVerifier->verify($accessToken);

        if (null === $verified) {
            throw $this->authenticationFailed();
        }

        $profile = $this->getCurrentUser->handle($verified->userId);

        if (null === $profile || $profile->id !== $verified->userId || !$this->sessionAccess->allows($verified->userId, $verified->sessionId)) {
            throw $this->authenticationFailed();
        }

        return new SelfValidatingPassport(new UserBadge(
            $verified->userId,
            static fn (string $userIdentifier): AuthenticatedUser => new AuthenticatedUser($profile, $verified->sessionId),
        ));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        return null;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->entryPoint->start($request, $exception);
    }

    private function accessToken(Request $request): string
    {
        $headers = $request->headers->all('authorization');

        if (1 !== count($headers)) {
            throw $this->authenticationFailed();
        }

        $header = $headers[0];
        if (!is_string($header) || 1 !== preg_match('/\ABearer ([^\s,]+)\z/D', $header, $matches)) {
            throw $this->authenticationFailed();
        }

        return $matches[1];
    }

    private function authenticationFailed(): CustomUserMessageAuthenticationException
    {
        return new CustomUserMessageAuthenticationException('Authentication is required.');
    }
}
