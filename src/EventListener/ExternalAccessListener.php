<?php

namespace App\EventListener;

use App\Api\ApiProblem;
use App\Entity\User;
use App\Security\McpSecurityResponder;
use App\Service\ExternalAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Enforces the "who may use it" settings for the access paths outside the web UI: the REST API answers with an
 * api_disabled problem, the MCP endpoint with a JSON-RPC error. Runs right after the firewall (priority 8) has
 * authenticated the token, and before the read-only scope check of the API (priority 6).
 */
final readonly class ExternalAccessListener
{
    public function __construct(
        private Security $security,
        private ExternalAccessPolicy $accessPolicy,
        private TranslatorInterface $translator,
    ) {}

    public static function isMcpRequest(Request $request): bool
    {
        return preg_match('#^/mcp(/|$)#', $request->getPathInfo()) === 1;
    }

    #[AsEventListener(event: KernelEvents::REQUEST, priority: 7)]
    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }

        $isApi = ApiRequestListener::isApiRequest($request);
        $isMcp = self::isMcpRequest($request);
        $user  = $isApi || $isMcp ? $this->security->getUser() : null;
        if (!$user instanceof User) {
            return;
        }

        if ($isApi && !$this->accessPolicy->allowsApi($user)) {
            throw ApiProblem::forbidden('api_disabled');
        }

        if ($isMcp && !$this->accessPolicy->allowsMcp($user)) {
            $event->setResponse(McpSecurityResponder::jsonRpcError(Response::HTTP_FORBIDDEN, $this->translator->trans('oauth.error.mcp_disabled', locale: $request->getLocale())));
        }
    }
}
