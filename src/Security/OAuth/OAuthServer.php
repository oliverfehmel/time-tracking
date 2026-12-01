<?php

namespace App\Security\OAuth;

use App\Entity\ApiToken;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Repository\OAuthAccessTokenRepository;
use App\Repository\OAuthAuthorizationCodeRepository;
use App\Repository\OAuthClientRepository;
use App\Repository\OAuthGrantRepository;
use App\Service\ExternalAccessPolicy;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Minimal OAuth 2.1 authorization server for MCP clients (see ADR 0002): dynamic client registration (RFC 7591),
 * authorization code flow with mandatory PKCE S256, rotating refresh tokens and token revocation (RFC 7009).
 *
 * All tokens and codes are random strings of which only the SHA-256 hash is stored. Access tokens are opaque and only
 * accepted by the MCP endpoint.
 */
final readonly class OAuthServer
{
    public const int CODE_TTL_SECONDS          = 300;
    public const int ACCESS_TOKEN_TTL_SECONDS  = 3600;
    public const int REFRESH_TOKEN_TTL_DAYS    = 90;
    /**
     * A rotated refresh token stays valid this long, so parallel refresh requests of one client do not fail. Kept
     * short: within it, whoever holds the previous token receives the current one without triggering reuse detection.
     */
    public const int REFRESH_GRACE_SECONDS     = 10;
    /** Registrations that never obtained a token are removed after this many days */
    public const int UNUSED_CLIENT_TTL_DAYS    = 7;
    public const int MAX_REDIRECT_URIS         = 10;
    public const string REFRESH_TOKEN_PREFIX   = 'ttr_';
    public const array AUTH_METHODS            = ['none', 'client_secret_basic', 'client_secret_post'];
    public const array GRANT_TYPES             = ['authorization_code', 'refresh_token'];

    public function __construct(
        private EntityManagerInterface $em,
        private OAuthClientRepository $clientRepo,
        private OAuthGrantRepository $grantRepo,
        private OAuthAccessTokenRepository $accessTokenRepo,
        private OAuthAuthorizationCodeRepository $codeRepo,
        private ClockInterface $clock,
        private ExternalAccessPolicy $accessPolicy,
        #[Autowire('%kernel.secret%')]
        #[SensitiveParameter]
        private string $secret,
    ) {}

    public static function hash(#[SensitiveParameter] string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Dynamic client registration (RFC 7591).
     *
     * @return array<string,mixed> the client information response
     * @throws OAuthError (invalid_redirect_uri, invalid_client_metadata)
     */
    public function register(mixed $metadata): array
    {
        if (!is_array($metadata) || ($metadata !== [] && array_is_list($metadata))) {
            throw new OAuthError('invalid_client_metadata', 'The request body must be a JSON object.');
        }

        $redirectUris = $metadata['redirect_uris'] ?? null;
        if (!is_array($redirectUris) || $redirectUris === [] || !array_is_list($redirectUris) || count($redirectUris) > self::MAX_REDIRECT_URIS) {
            throw new OAuthError('invalid_redirect_uri', sprintf('redirect_uris must be a list of 1 to %d URIs.', self::MAX_REDIRECT_URIS));
        }
        foreach ($redirectUris as $uri) {
            if (!is_string($uri) || !RedirectUriPolicy::isAllowed($uri)) {
                throw new OAuthError('invalid_redirect_uri', sprintf('Redirect URI "%s" is not allowed: use https, http on a loopback address or a private-use scheme, without fragment.', is_string($uri) ? $uri : get_debug_type($uri)));
            }
        }

        $authMethod = $metadata['token_endpoint_auth_method'] ?? 'client_secret_basic';
        if (!in_array($authMethod, self::AUTH_METHODS, true)) {
            throw new OAuthError('invalid_client_metadata', sprintf('token_endpoint_auth_method must be one of: %s.', implode(', ', self::AUTH_METHODS)));
        }

        $grantTypes = $metadata['grant_types'] ?? ['authorization_code'];
        if (!is_array($grantTypes) || !in_array('authorization_code', $grantTypes, true)
            || array_filter($grantTypes, static fn(mixed $type) => !in_array($type, self::GRANT_TYPES, true)) !== []) {
            throw new OAuthError('invalid_client_metadata', sprintf('grant_types must contain authorization_code and may only contain: %s.', implode(', ', self::GRANT_TYPES)));
        }

        $responseTypes = $metadata['response_types'] ?? ['code'];
        if ($responseTypes !== ['code']) {
            throw new OAuthError('invalid_client_metadata', 'response_types must be ["code"].');
        }

        if (isset($metadata['scope'])) {
            try {
                OAuthScope::parse(is_string($metadata['scope']) ? $metadata['scope'] : null);
            } catch (OAuthError $e) {
                throw new OAuthError('invalid_client_metadata', $e->description);
            }
        }

        $now = $this->now();
        $this->clientRepo->deleteUnusedRegisteredBefore($now->modify(sprintf('-%d days', self::UNUSED_CLIENT_TTL_DAYS)));

        $secret = $authMethod === 'none' ? null : OAuthClient::SECRET_PREFIX . bin2hex(random_bytes(32));
        $client = new OAuthClient(
            clientId: OAuthClient::ID_PREFIX . bin2hex(random_bytes(16)),
            name: self::clientName($metadata['client_name'] ?? null),
            redirectUris: array_values(array_unique($redirectUris)),
            createdAt: $now,
            clientSecretHash: $secret === null ? null : self::hash($secret),
        );

        $this->em->persist($client);
        $this->em->flush();

        $response = [
            'client_id'                  => $client->getClientId(),
            'client_id_issued_at'        => $now->getTimestamp(),
            'client_name'                => $client->getName(),
            'redirect_uris'              => $client->getRedirectUris(),
            // Refresh tokens are always issued and accepted, so the actual grant types are reported (RFC 7591 §3.2.1)
            'grant_types'                => self::GRANT_TYPES,
            'response_types'             => ['code'],
            'token_endpoint_auth_method' => $authMethod,
            'scope'                      => implode(' ', OAuthScope::ALL),
        ];
        if ($secret !== null) {
            $response['client_secret']            = $secret;
            $response['client_secret_expires_at'] = 0;
        }

        return $response;
    }

    /**
     * Validates the parameters of an authorization request.
     *
     * Every error is shown to the user instead of being redirected to the client (RFC 6749 §4.1.2.1 would allow the
     * latter once the redirect URI is valid): with open dynamic registration anybody can register any redirect URI, so
     * an automatic error redirect would make this server an open redirector (RFC 9700 §4.11.2). Only the user's own
     * decision on the consent page redirects.
     *
     * @param array<string,mixed> $params query (GET) or form (POST) parameters
     * @param list<string>        $resources the MCP endpoint URL(s) a "resource" parameter (RFC 8707) may name
     * @throws OAuthError
     */
    public function validateAuthorizationRequest(array $params, array $resources): AuthorizationRequest
    {
        $clientId = self::stringParam($params, 'client_id');
        $client   = $clientId === null ? null : $this->clientRepo->findOneByClientId($clientId);
        if ($client === null) {
            throw OAuthError::invalidRequest('Unknown or missing client_id.');
        }

        $requested   = self::stringParam($params, 'redirect_uri');
        $registered  = $client->getRedirectUris();
        $redirectUri = $requested !== null
            ? RedirectUriPolicy::match($registered, $requested)
            : (count($registered) === 1 ? $registered[0] : null);
        // Re-checked so that clients registered under older, looser rules cannot use URIs the policy now rejects
        if ($redirectUri === null || !RedirectUriPolicy::isAllowed($redirectUri)) {
            throw OAuthError::invalidRequest('The redirect_uri is missing or not registered for this client.');
        }

        if (self::stringParam($params, 'response_type') !== 'code') {
            throw new OAuthError('unsupported_response_type', 'Only response_type=code is supported.');
        }

        $challenge = self::stringParam($params, 'code_challenge');
        if (self::stringParam($params, 'code_challenge_method') !== 'S256' || $challenge === null || preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge) !== 1) {
            throw OAuthError::invalidRequest('PKCE is required: send code_challenge with code_challenge_method=S256.');
        }

        $scopes = OAuthScope::parse(self::stringParam($params, 'scope'));

        $resource = self::stringParam($params, 'resource');
        if ($resource !== null && !in_array(rtrim($resource, '/'), array_map(static fn(string $r) => rtrim($r, '/'), $resources), true)) {
            throw new OAuthError('invalid_target', 'The requested resource is not served by this authorization server.');
        }

        return new AuthorizationRequest($client, $redirectUri, self::stringParam($params, 'state'), $challenge, $scopes, $resource);
    }

    /**
     * Records the user's consent as a one-time authorization code.
     *
     * @return string the plain code for the redirect
     */
    public function issueCode(AuthorizationRequest $request, User $user, bool $allowWrite): string
    {
        $plain = bin2hex(random_bytes(32));
        $code  = new OAuthAuthorizationCode(
            client: $request->client,
            user: $user,
            codeHash: self::hash($plain),
            redirectUri: $request->redirectUri,
            codeChallenge: $request->codeChallenge,
            scope: $allowWrite && $request->wantsWrite() ? ApiToken::SCOPE_READ_WRITE : ApiToken::SCOPE_READ,
            expiresAt: $this->now()->modify(sprintf('+%d seconds', self::CODE_TTL_SECONDS)),
        );

        $this->em->persist($code);
        $this->em->flush();

        return $plain;
    }

    /**
     * Authenticates the client at the token and revocation endpoint: HTTP Basic (client_secret_basic), form fields
     * (client_secret_post) or only the client_id for public clients.
     *
     * @param array<string,mixed> $params form parameters
     * @throws OAuthError (invalid_client, invalid_request)
     */
    public function authenticateClient(?string $basicUser, #[SensitiveParameter] ?string $basicPassword, array $params): OAuthClient
    {
        $clientId = self::stringParam($params, 'client_id');
        $secret   = self::stringParam($params, 'client_secret');

        if ($basicUser !== null && $basicUser !== '') {
            // RFC 6749 §2.3.1: both values are form-urlencoded before they are joined
            $basicUser = urldecode($basicUser);
            if ($clientId !== null && $clientId !== $basicUser) {
                throw OAuthError::invalidRequest('client_id does not match the HTTP Basic credentials.');
            }
            $clientId = $basicUser;
            $secret   = urldecode((string) $basicPassword);
        }

        $client = $clientId === null ? null : $this->clientRepo->findOneByClientId($clientId);
        if ($client === null) {
            throw OAuthError::invalidClient('Unknown or missing client_id.');
        }

        if ($client->isConfidential() && ($secret === null || !hash_equals((string) $client->getClientSecretHash(), self::hash($secret)))) {
            throw OAuthError::invalidClient();
        }

        return $client;
    }

    /**
     * grant_type=authorization_code: exchanges a code (with its PKCE verifier) for tokens. A connection the user had
     * already granted to the same client is replaced.
     *
     * @param array<string,mixed> $params
     * @return array<string,int|string> the token response
     * @throws OAuthError
     */
    public function exchangeCode(OAuthClient $client, array $params): array
    {
        $plainCode = self::stringParam($params, 'code');
        $verifier  = self::stringParam($params, 'code_verifier');
        if ($plainCode === null || $verifier === null) {
            throw OAuthError::invalidRequest('code and code_verifier are required.');
        }

        $now  = $this->now();
        $code = $this->codeRepo->findOneByHash(self::hash($plainCode));
        if ($code === null || $code->getClient()->getId() !== $client->getId()) {
            throw OAuthError::invalidGrant('The authorization code is invalid.');
        }

        if ($code->isUsed()) {
            // A replayed code may have been intercepted: revoke what was issued for it (RFC 6749 §4.1.2).
            if ($code->getGrant() !== null) {
                $this->em->remove($code->getGrant());
                $this->em->flush();
            }
            throw OAuthError::invalidGrant('The authorization code was already used.');
        }

        if ($code->isExpired($now)) {
            throw OAuthError::invalidGrant('The authorization code has expired.');
        }

        $redirectUri = self::stringParam($params, 'redirect_uri');
        if ($redirectUri !== null && $redirectUri !== $code->getRedirectUri()) {
            throw OAuthError::invalidGrant('redirect_uri does not match the authorization request.');
        }

        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        if (preg_match('/^[A-Za-z0-9._~-]{43,128}$/', $verifier) !== 1 || !hash_equals($code->getCodeChallenge(), $challenge)) {
            throw OAuthError::invalidGrant('The code_verifier does not match the code_challenge.');
        }

        $this->assertMcpAllowed($code->getUser());

        // Claim the code atomically: of two parallel exchanges only one wins (single use, RFC 6749 §4.1.2).
        if (!$this->codeRepo->claim($code, $now)) {
            throw OAuthError::invalidGrant('The authorization code was already used.');
        }

        return $this->em->wrapInTransaction(function () use ($code, $client, $now): array {
            $this->grantRepo->deleteForUserAndClient($code->getUser(), $client);

            $grant = new OAuthGrant(
                user: $code->getUser(),
                client: $client,
                scope: $code->getScope(),
                refreshTokenFamily: bin2hex(random_bytes(16)),
                refreshTokenExpiresAt: $now->modify(sprintf('+%d days', self::REFRESH_TOKEN_TTL_DAYS)),
                createdAt: $now,
            );
            $grant->markUsed($now);
            $this->em->persist($grant);

            $code->markUsed($grant, $now);
            $client->markUsed($now);

            return $this->issueAccessToken($grant, $this->refreshTokenOf($grant->getRefreshTokenFamily(), $grant->getRefreshTokenGeneration()), $now);
        });
    }

    /**
     * grant_type=refresh_token: rotates the refresh token and issues a new access token.
     *
     * - A token of the current generation rotates to the next one.
     * - A token of the previous generation within the grace period (a parallel refresh of the same client) gets the
     *   current token again instead of forking the rotation, so whichever response the client keeps stays valid.
     * - A token of any older generation means it was used twice — possibly stolen: the connection is revoked
     *   (OAuth 2.1 §4.3.1, RFC 9700 §4.14.2). This works for any age, because the token names its family and
     *   generation.
     *
     * @param array<string,mixed> $params
     * @return array<string,int|string> the token response
     * @throws OAuthError
     */
    public function refresh(OAuthClient $client, array $params): array
    {
        $plain = self::stringParam($params, 'refresh_token');
        if ($plain === null) {
            throw OAuthError::invalidRequest('refresh_token is required.');
        }

        $now    = $this->now();
        $parsed = $this->parseRefreshToken($plain);
        $grant  = $parsed === null ? null : $this->grantRepo->findOneByRefreshTokenFamily($parsed[0]);
        if ($grant === null || $grant->getClient()->getId() !== $client->getId() || $grant->isExpired($now)) {
            throw OAuthError::invalidGrant('The refresh token is invalid or expired.');
        }

        $generation = $parsed[1];
        $current    = $grant->getRefreshTokenGeneration();
        $inGrace    = $generation === $current - 1 && $grant->isPreviousGenerationInGracePeriod($now);
        if ($generation > $current) {
            throw OAuthError::invalidGrant('The refresh token is invalid or expired.');
        }
        if ($generation < $current && !$inGrace) {
            $this->revokeGrant($grant);
            throw OAuthError::invalidGrant('The refresh token was already used; the connection has been revoked.');
        }

        $this->assertMcpAllowed($grant->getUser());

        if (self::stringParam($params, 'scope') !== null && OAuthScope::wantsWrite(OAuthScope::parse(self::stringParam($params, 'scope'))) && !$grant->allowsWrite()) {
            throw new OAuthError('invalid_scope', 'The connection was only granted read access.');
        }

        if (!$inGrace) {
            $grant->rotateRefreshToken(
                $now->modify(sprintf('+%d days', self::REFRESH_TOKEN_TTL_DAYS)),
                $now->modify(sprintf('+%d seconds', self::REFRESH_GRACE_SECONDS)),
            );
        }
        $grant->markUsed($now);
        $client->markUsed($now);
        $this->accessTokenRepo->deleteExpired($now, $grant);

        return $this->issueAccessToken($grant, $this->refreshTokenOf($grant->getRefreshTokenFamily(), $grant->getRefreshTokenGeneration()), $now);
    }

    /**
     * A refresh token names its family and generation and is signed with the app secret:
     * `ttr_<family>.<generation>.<HMAC-SHA256>`. Nothing secret is stored; the signature makes it unforgeable.
     */
    private function refreshTokenOf(string $family, int $generation): string
    {
        return sprintf('%s%s.%d.%s', self::REFRESH_TOKEN_PREFIX, $family, $generation, $this->refreshTokenSignature($family, $generation));
    }

    /**
     * @return array{0: string, 1: int}|null family and generation of a validly signed refresh token
     */
    private function parseRefreshToken(#[SensitiveParameter] string $token): ?array
    {
        if (preg_match('/^' . self::REFRESH_TOKEN_PREFIX . '([0-9a-f]{32})\.([1-9]\d{0,8})\.([0-9a-f]{64})$/', $token, $m) !== 1) {
            return null;
        }

        return hash_equals($this->refreshTokenSignature($m[1], (int) $m[2]), $m[3]) ? [$m[1], (int) $m[2]] : null;
    }

    private function refreshTokenSignature(string $family, int $generation): string
    {
        return hash_hmac('sha256', 'oauth-refresh:' . $family . ':' . $generation, $this->secret);
    }

    /**
     * Token revocation (RFC 7009): an access token is revoked alone, a refresh token revokes the whole connection.
     * Unknown tokens and tokens of other clients are ignored.
     */
    public function revoke(OAuthClient $client, #[SensitiveParameter] string $token): void
    {
        $hash = self::hash($token);

        if (str_starts_with($token, OAuthAccessToken::PREFIX)) {
            $accessToken = $this->accessTokenRepo->findOneByHash($hash);
            if ($accessToken !== null && $accessToken->getGrant()->getClient()->getId() === $client->getId()) {
                $this->em->remove($accessToken);
                $this->em->flush();
            }

            return;
        }

        $parsed = $this->parseRefreshToken($token);
        $grant  = $parsed === null ? null : $this->grantRepo->findOneByRefreshTokenFamily($parsed[0]);
        if ($grant !== null && $grant->getClient()->getId() === $client->getId()) {
            $this->revokeGrant($grant);
        }
    }

    /**
     * Disconnects an app (profile or admin page): the grant and all its tokens are deleted.
     */
    public function revokeGrant(OAuthGrant $grant): void
    {
        $this->em->remove($grant);
        $this->em->flush();
    }

    /**
     * Resolves a bearer token of the MCP endpoint; null for unknown or expired tokens.
     */
    public function findValidAccessToken(#[SensitiveParameter] string $plain): ?OAuthAccessToken
    {
        if (!str_starts_with($plain, OAuthAccessToken::PREFIX)) {
            return null;
        }

        $now   = $this->now();
        $token = $this->accessTokenRepo->findOneByHash(self::hash($plain));
        if ($token === null || $token->isExpired($now)) {
            return null;
        }

        if ($token->getGrant()->markUsed($now)) {
            $this->em->flush();
        }

        return $token;
    }

    /**
     * Deletes expired codes, tokens and connections and abandoned registrations.
     *
     * @return array{codes: int, accessTokens: int, grants: int, clients: int}
     */
    public function purge(): array
    {
        $now = $this->now();

        return [
            'codes'        => $this->codeRepo->deleteExpiredBefore($now->modify('-1 day')),
            'accessTokens' => $this->accessTokenRepo->deleteExpired($now),
            'grants'       => $this->grantRepo->deleteExpired($now),
            'clients'      => $this->clientRepo->deleteUnusedRegisteredBefore($now->modify(sprintf('-%d days', self::UNUSED_CLIENT_TTL_DAYS))),
        ];
    }

    /**
     * @return array<string,int|string>
     */
    private function issueAccessToken(OAuthGrant $grant, string $refreshToken, DateTimeImmutable $now): array
    {
        $plain = OAuthAccessToken::PREFIX . bin2hex(random_bytes(32));
        $this->em->persist(new OAuthAccessToken($grant, self::hash($plain), $now->modify(sprintf('+%d seconds', self::ACCESS_TOKEN_TTL_SECONDS))));
        $this->em->flush();

        return [
            'access_token'  => $plain,
            'token_type'    => 'Bearer',
            'expires_in'    => self::ACCESS_TOKEN_TTL_SECONDS,
            'refresh_token' => $refreshToken,
            'scope'         => OAuthScope::toOAuth($grant->getScope()),
        ];
    }

    /**
     * Tokens are only issued while the organisation allows this user to use the MCP server.
     */
    private function assertMcpAllowed(User $user): void
    {
        if (!$this->accessPolicy->allowsMcp($user)) {
            throw OAuthError::invalidGrant('MCP access is disabled for this user by the organisation.');
        }
    }

    private static function clientName(mixed $name): string
    {
        $name = is_string($name) ? trim((string) preg_replace('/[\p{C}]+/u', ' ', $name)) : '';

        return mb_substr($name, 0, 100);
    }

    /**
     * @param array<string,mixed> $params
     */
    private static function stringParam(array $params, string $name): ?string
    {
        $value = $params[$name] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
