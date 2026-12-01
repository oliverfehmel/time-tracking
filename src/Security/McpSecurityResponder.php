<?php

namespace App\Security;

use App\Security\OAuth\OAuthMetadata;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;
use Symfony\Component\Security\Http\Authorization\AccessDeniedHandlerInterface;

/**
 * 401/403 of the MCP firewall. A 401 points to the protected resource metadata (RFC 9728), from which MCP clients
 * discover the authorization server and start the OAuth flow.
 */
final readonly class McpSecurityResponder implements AuthenticationEntryPointInterface, AuthenticationFailureHandlerInterface, AccessDeniedHandlerInterface
{
    public function __construct(private OAuthMetadata $metadata) {}

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return $this->unauthorized(null);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return $this->unauthorized('invalid_token');
    }

    public function handle(Request $request, AccessDeniedException $accessDeniedException): Response
    {
        return self::jsonRpcError(Response::HTTP_FORBIDDEN, 'Access denied.');
    }

    /**
     * A JSON-RPC error object as HTTP response, the shape MCP clients expect from the endpoint.
     */
    public static function jsonRpcError(int $status, string $message, array $headers = []): JsonResponse
    {
        return new JsonResponse(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => $message]],
            $status,
            $headers,
        );
    }

    private function unauthorized(?string $error): Response
    {
        $challenge = sprintf('Bearer resource_metadata="%s"', $this->metadata->protectedResourceMetadataUrl());
        if ($error !== null) {
            $challenge .= sprintf(', error="%s"', $error);
        }

        return self::jsonRpcError(Response::HTTP_UNAUTHORIZED, 'Authentication required.', ['WWW-Authenticate' => $challenge]);
    }
}
