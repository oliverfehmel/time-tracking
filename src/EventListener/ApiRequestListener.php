<?php

namespace App\EventListener;

use App\Api\ApiProblem;
use App\Security\BearerCredential;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Request handling specific to /api/v1: rejects writes with read-only tokens, right after the firewall has
 * authenticated the token.
 *
 * The language of messages comes from {@see AcceptLanguageListener}; whether the user may use the API at all is
 * checked before, by {@see ExternalAccessListener}.
 */
final readonly class ApiRequestListener
{
    public static function isApiRequest(Request $request): bool
    {
        return preg_match('#^/api/v1(/|$)#', $request->getPathInfo()) === 1;
    }

    /**
     * Runs after the firewall (priority 8), which authenticates the token and stores it on the request, and after
     * {@see ExternalAccessListener} (priority 7), so a disabled API is reported as such.
     */
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
    public function enforceTokenScope(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isApiRequest($request) || $request->isMethodSafe()) {
            return;
        }

        $token = $request->attributes->get(BearerCredential::REQUEST_ATTRIBUTE);
        if ($token instanceof BearerCredential && !$token->allowsWrite()) {
            throw ApiProblem::forbidden('read_only_token');
        }
    }
}
