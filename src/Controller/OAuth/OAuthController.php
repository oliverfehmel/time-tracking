<?php

namespace App\Controller\OAuth;

use App\Security\OAuth\OAuthError;
use App\Security\OAuth\OAuthServer;
use App\Service\ExternalAccessPolicy;
use JsonException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public, machine-facing OAuth endpoints for MCP clients (see ADR 0002): dynamic client registration, token and
 * revocation endpoint. Clients authenticate themselves (client_id, secret or PKCE), not with a session — that is why
 * this controller has no #[IsGranted]. Responses follow the OAuth specs (JSON error objects, no-store).
 */
final class OAuthController extends AbstractController
{
    public function __construct(
        private readonly OAuthServer $server,
        private readonly ExternalAccessPolicy $accessPolicy,
    ) {}

    /**
     * Browser-based clients (e.g. the MCP Inspector) call these endpoints cross-origin. They carry no cookies, so any
     * origin may read the responses.
     */
    public static function cors(Response $response): Response
    {
        $response->headers->set('Access-Control-Allow-Origin', '*');
        $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, OPTIONS');
        $response->headers->set('Access-Control-Allow-Headers', 'Authorization, Content-Type, MCP-Protocol-Version');
        $response->headers->set('Access-Control-Max-Age', '86400');

        return $response;
    }

    #[Route('/oauth/register', name: '_oauth_register', methods: ['POST'])]
    public function register(Request $request, RateLimiterFactoryInterface $oauthRegisterLimiter): Response
    {
        $this->assertEnabled();

        $limit = $oauthRegisterLimiter->create((string) $request->getClientIp())->consume();
        if (!$limit->isAccepted()) {
            return $this->json(
                ['error' => 'temporarily_unavailable', 'error_description' => 'Too many client registrations from this address, try again later.'],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => (string) max(1, $limit->getRetryAfter()->getTimestamp() - time())],
            );
        }

        try {
            try {
                $metadata = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new OAuthError('invalid_client_metadata', 'The request body must be a JSON object.');
            }

            return $this->json($this->server->register($metadata), Response::HTTP_CREATED);
        } catch (OAuthError $error) {
            return $this->error($error);
        }
    }

    #[Route('/oauth/token', name: '_oauth_token', methods: ['POST'])]
    public function token(Request $request): Response
    {
        $this->assertEnabled();
        $params = $request->request->all();

        try {
            $client = $this->server->authenticateClient($request->getUser(), $request->getPassword(), $params);

            return $this->json(match ($params['grant_type'] ?? null) {
                'authorization_code' => $this->server->exchangeCode($client, $params),
                'refresh_token'      => $this->server->refresh($client, $params),
                default              => throw new OAuthError('unsupported_grant_type', 'grant_type must be authorization_code or refresh_token.'),
            });
        } catch (OAuthError $error) {
            return $this->error($error, $request->getUser() !== null);
        }
    }

    #[Route('/oauth/revoke', name: '_oauth_revoke', methods: ['POST'])]
    public function revoke(Request $request): Response
    {
        $this->assertEnabled();
        $params = $request->request->all();

        try {
            $client = $this->server->authenticateClient($request->getUser(), $request->getPassword(), $params);
            $token  = $params['token'] ?? null;
            if (!is_string($token) || $token === '') {
                throw OAuthError::invalidRequest('token is required.');
            }

            $this->server->revoke($client, $token);

            return $this->json([]);
        } catch (OAuthError $error) {
            return $this->error($error, $request->getUser() !== null);
        }
    }

    #[Route('/oauth/register', name: '_oauth_register_preflight', methods: ['OPTIONS'])]
    #[Route('/oauth/token', name: '_oauth_token_preflight', methods: ['OPTIONS'])]
    #[Route('/oauth/revoke', name: '_oauth_revoke_preflight', methods: ['OPTIONS'])]
    #[Route('/.well-known/oauth-protected-resource', name: '_oauth_protected_resource_preflight', methods: ['OPTIONS'])]
    #[Route('/.well-known/oauth-protected-resource/mcp', name: '_oauth_protected_resource_mcp_preflight', methods: ['OPTIONS'])]
    #[Route('/.well-known/oauth-authorization-server', name: '_oauth_authorization_server_preflight', methods: ['OPTIONS'])]
    #[Route('/.well-known/oauth-authorization-server/mcp', name: '_oauth_authorization_server_mcp_preflight', methods: ['OPTIONS'])]
    public function preflight(): Response
    {
        return self::cors(new Response(status: Response::HTTP_NO_CONTENT));
    }

    /**
     * @param array<mixed>|object $data
     */
    protected function json(mixed $data, int $status = 200, array $headers = [], array $context = []): JsonResponse
    {
        $response = new JsonResponse($data === [] ? new \stdClass() : $data, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache'] + $headers);

        return self::cors($response);
    }

    private function error(OAuthError $error, bool $usedBasicAuth = false): JsonResponse
    {
        $headers = $error->status === Response::HTTP_UNAUTHORIZED && $usedBasicAuth ? ['WWW-Authenticate' => 'Basic realm="oauth"'] : [];

        return $this->json($error->toArray(), $error->status, $headers);
    }

    private function assertEnabled(): void
    {
        if (!$this->accessPolicy->isMcpEnabled()) {
            throw new NotFoundHttpException();
        }
    }
}
