<?php

namespace App\Security;

use App\Entity\ApiToken;
use App\Security\OAuth\OAuthServer;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/**
 * Authenticates requests to the MCP endpoint: OAuth access tokens (`tto_…`, issued to clients such as claude.ai) and
 * personal API tokens (`tt_…`, for clients configured with a static header such as Claude Code). The credential is
 * stored as request attribute {@see BearerCredential::REQUEST_ATTRIBUTE} for the scope checks of the tools.
 */
final readonly class McpTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(
        private ApiTokenHandler $apiTokenHandler,
        private OAuthServer $oauthServer,
        private RequestStack $requestStack,
    ) {}

    public function getUserBadgeFrom(#[SensitiveParameter] string $accessToken): UserBadge
    {
        if (str_starts_with($accessToken, ApiToken::PREFIX)) {
            return $this->apiTokenHandler->getUserBadgeFrom($accessToken);
        }

        $token = $this->oauthServer->findValidAccessToken($accessToken);
        if ($token === null) {
            throw new BadCredentialsException('Invalid or expired access token.');
        }

        $this->requestStack->getCurrentRequest()?->attributes->set(BearerCredential::REQUEST_ATTRIBUTE, $token);

        $user = $token->getGrant()->getUser();

        return new UserBadge($user->getUserIdentifier(), static fn() => $user);
    }
}
