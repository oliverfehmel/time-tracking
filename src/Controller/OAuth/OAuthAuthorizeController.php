<?php

namespace App\Controller\OAuth;

use App\Entity\User;
use App\Security\OAuth\AuthorizationRequest;
use App\Security\OAuth\OAuthError;
use App\Security\OAuth\OAuthMetadata;
use App\Security\OAuth\OAuthServer;
use App\Service\ExternalAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Authorization endpoint: the logged-in user decides whether an MCP client (e.g. claude.ai) may access their time
 * tracking. Not logged in, the firewall sends the user to the login page and back here afterwards.
 */
#[IsGranted('ROLE_USER')]
final class OAuthAuthorizeController extends AbstractController
{
    public function __construct(
        private readonly OAuthServer $server,
        private readonly OAuthMetadata $metadata,
        private readonly ExternalAccessPolicy $accessPolicy,
    ) {}

    #[Route('/oauth/authorize', name: '_oauth_authorize', methods: ['GET', 'POST'])]
    public function authorize(Request $request, #[CurrentUser] User $user): Response
    {
        if (!$this->accessPolicy->isMcpEnabled()) {
            throw new NotFoundHttpException();
        }

        $params = $request->isMethod('POST') ? $request->request->all() : $request->query->all();

        try {
            $authRequest = $this->server->validateAuthorizationRequest($params, $this->metadata->acceptedResources());
        } catch (OAuthError $error) {
            // Never redirected, see OAuthServer::validateAuthorizationRequest()
            return $this->failure('oauth.error.invalid_request', Response::HTTP_BAD_REQUEST, $error->error . ': ' . $error->description);
        }

        if (!$this->accessPolicy->allowsMcp($user)) {
            return $this->failure('oauth.error.mcp_disabled', Response::HTTP_FORBIDDEN);
        }

        // An admin impersonating a user must not create a connection that outlives the impersonation.
        if ($this->isGranted('IS_IMPERSONATOR')) {
            return $this->failure('oauth.error.impersonation', Response::HTTP_FORBIDDEN);
        }

        if ($request->isMethod('GET')) {
            return self::denyFraming($this->render('oauth/authorize.html.twig', [
                'authRequest'  => $authRequest,
                'redirectHost' => self::describeRedirect($authRequest->redirectUri),
            ]));
        }

        if (!$this->isCsrfTokenValid('oauth_authorize', (string) $request->request->get('_token'))) {
            return $this->failure('flash.invalid_csrf', Response::HTTP_BAD_REQUEST);
        }

        if ($request->request->get('decision') !== 'allow') {
            return $this->redirectToClient($authRequest->redirectUri, $authRequest->state, [
                'error'             => 'access_denied',
                'error_description' => 'The user denied the request.',
            ]);
        }

        $code = $this->server->issueCode($authRequest, $user, $request->request->getBoolean('allow_write'));

        return $this->redirectToClient($authRequest->redirectUri, $authRequest->state, ['code' => $code]);
    }

    /**
     * Where the authorization code goes, as shown on the consent page: the host of a web redirect, the scheme of an app.
     */
    public static function describeRedirect(string $redirectUri): string
    {
        $parts = parse_url($redirectUri);
        $host  = is_array($parts) ? ($parts['host'] ?? null) : null;

        return $host !== null && $host !== '' ? $host : (is_array($parts) ? ($parts['scheme'] ?? $redirectUri) . '://' : $redirectUri);
    }

    /**
     * @param array<string,string> $params
     */
    private function redirectToClient(string $redirectUri, ?string $state, array $params): RedirectResponse
    {
        if ($state !== null) {
            $params['state'] = $state;
        }
        // RFC 9207: tells the client which authorization server answered (mix-up protection)
        $params['iss'] = $this->metadata->issuer();

        $url = $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return new RedirectResponse($url);
    }

    private function failure(string $messageKey, int $status, ?string $detail = null): Response
    {
        return self::denyFraming($this->render('oauth/error.html.twig', ['messageKey' => $messageKey, 'detail' => $detail], new Response(status: $status)));
    }

    /**
     * The consent page must not be embedded by other sites (clickjacking, RFC 6749 §10.13).
     */
    private static function denyFraming(Response $response): Response
    {
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Content-Security-Policy', "frame-ancestors 'none'");

        return $response;
    }
}
