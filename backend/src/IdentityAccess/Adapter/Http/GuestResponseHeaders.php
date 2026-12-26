<?php

declare(strict_types=1);

namespace App\IdentityAccess\Adapter\Http;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

#[AsEventListener]
final class GuestResponseHeaders
{
    public function __invoke(ResponseEvent $event): void
    {
        if (1 === preg_match('~^/api/v1/(?:guests|guest-invitations)(?:/|$)~D', $event->getRequest()->getPathInfo())) {
            $headers = $event->getResponse()->headers;
            $headers->set('Cache-Control', 'no-store');
            $headers->set('Referrer-Policy', 'no-referrer');
        }
    }
}
