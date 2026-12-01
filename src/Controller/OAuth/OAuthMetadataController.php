<?php

namespace App\Controller\OAuth;

use App\Security\OAuth\OAuthMetadata;
use App\Service\ExternalAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public discovery documents MCP clients read before they connect (see ADR 0002). Hidden while the MCP server is
 * switched off in the general settings.
 */
final class OAuthMetadataController extends AbstractController
{
    public function __construct(
        private readonly OAuthMetadata $metadata,
        private readonly ExternalAccessPolicy $accessPolicy,
    ) {}

    #[Route('/.well-known/oauth-protected-resource', name: '_oauth_protected_resource', methods: ['GET'])]
    #[Route('/.well-known/oauth-protected-resource/mcp', name: '_oauth_protected_resource_mcp', methods: ['GET'])]
    public function protectedResource(): JsonResponse
    {
        return $this->document($this->metadata->protectedResource());
    }

    #[Route('/.well-known/oauth-authorization-server', name: '_oauth_authorization_server', methods: ['GET'])]
    #[Route('/.well-known/oauth-authorization-server/mcp', name: '_oauth_authorization_server_mcp', methods: ['GET'])]
    public function authorizationServer(): JsonResponse
    {
        return $this->document($this->metadata->authorizationServer());
    }

    /**
     * @param array<string,mixed> $document
     */
    private function document(array $document): JsonResponse
    {
        if (!$this->accessPolicy->isMcpEnabled()) {
            throw new NotFoundHttpException();
        }

        // The URLs come from the request's host: no shared caching, so a forged Host header cannot poison a proxy cache
        return OAuthController::cors(new JsonResponse($document, headers: ['Cache-Control' => 'private, max-age=3600', 'Vary' => 'Host']));
    }
}
