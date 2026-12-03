<?php

namespace App\EventListener;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The access paths for programs — the REST API (/api/v1) and the MCP server (/mcp) — answer in the language of the
 * Accept-Language header (de/en), otherwise in the default locale. The web UI keeps the default locale.
 *
 * Sets the request locale, from which Symfony's LocaleAwareListener (priority 15) sets the translator's locale for the
 * whole request; on /mcp that covers every JSON-RPC message, also each message of a batch, which share one request.
 */
final readonly class AcceptLanguageListener
{
    public const array LOCALES = ['de', 'en'];

    public function __construct(
        #[Autowire('%kernel.default_locale%')]
        private string $defaultLocale,
    ) {}

    // Before the router (32), which already throws 404/405 problems that must be translated, too.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 40)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !(ApiRequestListener::isApiRequest($request) || ExternalAccessListener::isMcpRequest($request))) {
            return;
        }

        $request->setLocale($this->negotiate($request));
    }

    private function negotiate(Request $request): string
    {
        // getPreferredLanguage() returns the first entry when nothing matches, so the default locale goes first.
        $locales = array_values(array_unique([$this->defaultLocale, ...self::LOCALES]));

        return $request->getPreferredLanguage($locales) ?? $this->defaultLocale;
    }
}
