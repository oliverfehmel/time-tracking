<?php

namespace App\EventListener;

use App\Api\ApiProblem;
use App\Security\BearerCredential;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Request handling specific to /api/v1:
 * - picks the language for messages from Accept-Language (de/en), before translators read the request locale;
 * - rejects writes with read-only tokens, right after the firewall has authenticated the token.
 *
 * Whether the user may use the API at all is checked before, by {@see ExternalAccessListener}.
 */
final readonly class ApiRequestListener
{
    public const array LOCALES = ['de', 'en'];

    public function __construct(
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {}

    public static function isApiRequest(Request $request): bool
    {
        return preg_match('#^/api/v1(/|$)#', $request->getPathInfo()) === 1;
    }

    // Before the router (32), which already throws 404/405 problems that must be translated, too.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 40)]
    public function setLocale(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !self::isApiRequest($request)) {
            return;
        }

        // getPreferredLanguage() returns the first entry when nothing matches, so the default locale goes first.
        $locales = array_values(array_unique([$this->defaultLocale, ...self::LOCALES]));
        $request->setLocale($request->getPreferredLanguage($locales) ?? $this->defaultLocale);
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
