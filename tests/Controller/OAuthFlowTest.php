<?php

namespace App\Tests\Controller;

use App\Entity\ExternalAccess;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The OAuth flow an MCP client such as claude.ai goes through: discovery, dynamic client registration, login and
 * consent, code exchange with PKCE, MCP calls with the access token, refresh and revocation.
 */
final class OAuthFlowTest extends FunctionalTestCase
{
    private const string REDIRECT = 'https://claude.example/api/mcp/auth_callback';

    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory->settings(['mcpAccess' => ExternalAccess::Everyone]);
        $this->verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
    }

    public function testDiscoveryAndRegistrationAreHiddenWhileMcpIsDisabled(): void
    {
        $this->factory->settings(['mcpAccess' => ExternalAccess::Disabled]);

        $this->client->request('GET', '/.well-known/oauth-authorization-server');
        self::assertResponseStatusCodeSame(404);

        $this->client->request('GET', '/.well-known/oauth-protected-resource/mcp');
        self::assertResponseStatusCodeSame(404);

        $this->register();
        self::assertResponseStatusCodeSame(404);
    }

    public function testRegistrationIsRateLimitedPerAddress(): void
    {
        $ip = '192.0.2.' . random_int(1, 254);
        /** @var RateLimiterFactoryInterface $factory */
        $factory = self::getContainer()->get('limiter.oauth_register');
        $limiter = $factory->create($ip);
        $limiter->reset();
        $limiter->consume($limiter->consume(0)->getRemainingTokens());

        try {
            $this->client->request('POST', '/oauth/register', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip], json_encode([
                'redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'none',
            ], JSON_THROW_ON_ERROR));

            self::assertResponseStatusCodeSame(429);
            self::assertSame('temporarily_unavailable', $this->json()['error']);
            self::assertGreaterThan(0, (int) $this->client->getResponse()->headers->get('Retry-After'));
        } finally {
            $limiter->reset();
        }
    }

    public function testRegistrationLimitIsPerAddressAndCreatesNoClient(): void
    {
        $limited = '198.51.100.' . random_int(1, 254);
        $other   = '203.0.113.' . random_int(1, 254);
        /** @var RateLimiterFactoryInterface $factory */
        $factory = self::getContainer()->get('limiter.oauth_register');
        $limiter = $factory->create($limited);
        $limiter->reset();
        $factory->create($other)->reset();
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
        $clients = $this->em->getRepository(OAuthClient::class)->count([]);

        try {
            $this->registerFrom($limited);
            self::assertResponseStatusCodeSame(429);
            self::assertSame($clients, $this->em->getRepository(OAuthClient::class)->count([]));

            $this->registerFrom($other);
            self::assertResponseStatusCodeSame(201);
        } finally {
            $limiter->reset();
            $factory->create($other)->reset();
        }
    }

    public function testParallelRefreshWithinTheGracePeriodAndReuseAfterIt(): void
    {
        self::mockTime('2026-11-05 10:00:00');
        $user = $this->factory->user();
        $this->loginAs($user);
        $client = $this->register();
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->consent($client['client_id']), 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);

        $first = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertResponseIsSuccessful();

        // A second request of the same client with the old token, a few seconds later: the same current refresh token
        self::mockTime('2026-11-05 10:00:09');
        $parallel = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertResponseIsSuccessful();
        self::assertSame($first['refresh_token'], $parallel['refresh_token']);
        self::assertSame(200, $this->mcpInitialize($parallel['access_token']));

        // After the grace period the old token can only be a copy: the connection and all its tokens are revoked
        self::mockTime('2026-11-05 10:00:30');
        $reuse = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $reuse['error']);
        self::assertNull($this->em->getRepository(OAuthGrant::class)->findOneBy(['user' => $user]));
        self::assertSame(401, $this->mcpInitialize($first['access_token']));

        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertSame('invalid_grant', $this->json()['error']);
    }

    public function testDiscoveryDocuments(): void
    {
        $resource = $this->getJson('/.well-known/oauth-protected-resource/mcp');
        self::assertSame('http://localhost/mcp', $resource['resource']);
        self::assertSame(['http://localhost'], $resource['authorization_servers']);
        self::assertSame('*', $this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));

        $server = $this->getJson('/.well-known/oauth-authorization-server');
        self::assertSame('http://localhost', $server['issuer']);
        self::assertSame('http://localhost/oauth/authorize', $server['authorization_endpoint']);
        self::assertSame('http://localhost/oauth/token', $server['token_endpoint']);
        self::assertSame('http://localhost/oauth/register', $server['registration_endpoint']);
        self::assertSame(['S256'], $server['code_challenge_methods_supported']);
    }

    public function testFullFlowFromRegistrationToMcpCall(): void
    {
        $user   = $this->factory->user(name: 'Max Mobil');
        $client = $this->register();
        self::assertResponseStatusCodeSame(201);
        self::assertStringStartsWith('ttc_', $client['client_id']);
        self::assertArrayNotHasKey('client_secret', $client);

        // Not logged in: the firewall sends the user to the login page first
        $this->client->request('GET', $this->authorizeUrl($client['client_id']));
        self::assertResponseRedirects('http://localhost/login');

        $this->loginAs($user);
        $code = $this->consent($client['client_id']);

        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        self::assertSame('Bearer', $tokens['token_type']);
        self::assertSame(3600, $tokens['expires_in']);
        self::assertSame('read write', $tokens['scope']);
        self::assertStringStartsWith('tto_', $tokens['access_token']);
        self::assertStringStartsWith('ttr_', $tokens['refresh_token']);

        $status = $this->mcpStatus($tokens['access_token']);
        self::assertSame('Max Mobil', $status['user']['name']);
        self::assertTrue($status['permissions']['write']);

        // Refresh rotates the refresh token; the old access token stays valid until it expires
        $refreshed = $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertResponseIsSuccessful();
        self::assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
        self::assertSame('Max Mobil', $this->mcpStatus($refreshed['access_token'])['user']['name']);

        // The connection shows up in the profile and can be disconnected there
        $this->client->request('GET', '/profile/api-tokens');
        self::assertSelectorTextContains('[data-testid="oauth-grants"]', 'Claude Test');
        self::assertSelectorTextContains('[data-testid="mcp-url"]', 'http://localhost/mcp');

        $grant = $this->em->getRepository(OAuthGrant::class)->findOneBy(['user' => $user]);
        $token = $this->csrfTokenFor('/profile/api-tokens', '/profile/api-tokens/connections/' . $grant->getId() . '/revoke');
        $this->client->request('POST', '/profile/api-tokens/connections/' . $grant->getId() . '/revoke', ['_token' => $token]);
        self::assertResponseRedirects('/profile/api-tokens');

        $this->mcpInitialize($refreshed['access_token']);
        self::assertResponseStatusCodeSame(401);
        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $refreshed['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertSame('invalid_grant', $this->json()['error']);
    }

    public function testReadOnlyConsent(): void
    {
        $user   = $this->factory->user();
        $client = $this->register();
        $this->loginAs($user);

        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->consent($client['client_id'], allowWrite: false), 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);

        self::assertSame('read', $tokens['scope']);
        self::assertFalse($this->mcpStatus($tokens['access_token'])['permissions']['write']);
    }

    public function testCodeCanOnlyBeUsedOnceAndAReplayRevokesTheConnection(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();
        $code   = $this->consent($client['client_id']);
        $params = ['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier];

        $tokens = $this->token($params);
        self::assertResponseIsSuccessful();

        $this->token($params);
        self::assertResponseStatusCodeSame(400);
        self::assertSame('invalid_grant', $this->json()['error']);

        $this->mcpInitialize($tokens['access_token']);
        self::assertResponseStatusCodeSame(401);
    }

    public function testCodeExchangeChecksVerifierAndClient(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();
        $other  = $this->register();
        $code   = $this->consent($client['client_id']);

        $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id'], 'code_verifier' => str_repeat('a', 43)]);
        self::assertSame('invalid_grant', $this->json()['error']);

        $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $other['client_id'], 'code_verifier' => $this->verifier]);
        self::assertSame('invalid_grant', $this->json()['error']);

        $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => 'ttc_unknown', 'code_verifier' => $this->verifier]);
        self::assertResponseStatusCodeSame(401);
        self::assertSame('invalid_client', $this->json()['error']);

        $this->token(['grant_type' => 'password', 'client_id' => $client['client_id']]);
        self::assertSame('unsupported_grant_type', $this->json()['error']);
    }

    public function testConfidentialClientMustAuthenticate(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register(['token_endpoint_auth_method' => 'client_secret_basic']);
        self::assertStringStartsWith('tts_', $client['client_secret']);
        $code = $this->consent($client['client_id']);

        $this->token(['grant_type' => 'authorization_code', 'code' => $code, 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);
        self::assertResponseStatusCodeSame(401);

        $this->client->request('POST', '/oauth/token', ['grant_type' => 'authorization_code', 'code' => $code, 'code_verifier' => $this->verifier], [], [
            'PHP_AUTH_USER' => $client['client_id'],
            'PHP_AUTH_PW'   => $client['client_secret'],
        ]);
        self::assertResponseIsSuccessful();
        self::assertArrayHasKey('access_token', $this->json());
    }

    public function testDenyAndInvalidAuthorizationRequests(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();

        // Deny: back to the client with access_denied and the state
        $crawler = $this->client->request('GET', $this->authorizeUrl($client['client_id']));
        $this->client->submit($crawler->filter('button[value="deny"]')->form());
        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT . '?error=access_denied', $location);
        self::assertStringContainsString('state=xyz', $location);

        // Unknown client and unregistered redirect URI: shown to the user, never redirected
        $this->client->request('GET', $this->authorizeUrl('ttc_unknown'));
        self::assertResponseStatusCodeSame(400);
        self::assertSelectorExists('[data-testid="oauth-error"]');

        $this->client->request('GET', $this->authorizeUrl($client['client_id'], ['redirect_uri' => 'https://evil.example/cb']));
        self::assertResponseStatusCodeSame(400);

        // Other errors are shown, too, never redirected: registration is open, so a redirect would be an open redirect
        foreach ([
            ['code_challenge_method' => 'plain'],
            ['scope' => 'admin'],
            ['resource' => 'https://other.example/mcp'],
            ['response_type' => 'token'],
        ] as $override) {
            $this->client->request('GET', $this->authorizeUrl($client['client_id'], $override));
            self::assertResponseStatusCodeSame(400, json_encode($override));
            self::assertFalse($this->client->getResponse()->headers->has('Location'));
            self::assertSame('DENY', $this->client->getResponse()->headers->get('X-Frame-Options'));
        }
    }

    public function testConsentPageCannotBeFramed(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();

        $this->client->request('GET', $this->authorizeUrl($client['client_id']));

        self::assertResponseIsSuccessful();
        self::assertSame('DENY', $this->client->getResponse()->headers->get('X-Frame-Options'));
        self::assertSame("frame-ancestors 'none'", $this->client->getResponse()->headers->get('Content-Security-Policy'));
    }

    public function testConnectionsCanOnlyBeRevokedByTheirOwnerOrAnAdmin(): void
    {
        $owner = $this->factory->user();
        $other = $this->factory->user();
        $admin = $this->factory->admin();
        $this->loginAs($owner);
        $client = $this->register();
        $this->token(['grant_type' => 'authorization_code', 'code' => $this->consent($client['client_id']), 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);
        $grantId = $this->em->getRepository(OAuthGrant::class)->findOneBy(['user' => $owner])->getId();

        // Another user: the connection does not exist for them
        $this->loginAs($other);
        $this->client->request('POST', '/profile/api-tokens/connections/' . $grantId . '/revoke', ['_token' => 'x']);
        self::assertSame(404, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->headers->get('X-Debug-Exception') . ' ' . $this->client->getResponse()->headers->get('Location'));

        // Regular users cannot use the admin route
        $this->client->request('POST', '/admin/users/oauth-grants/' . $grantId . '/revoke', ['_token' => 'x']);
        self::assertResponseStatusCodeSame(403);

        // An admin sees the connection on the user page and disconnects it there
        $this->loginAs($admin);
        $crawler = $this->client->request('GET', '/admin/users/' . $owner->getId() . '/edit');
        self::assertSelectorTextContains('[data-testid="oauth-grants"]', 'Claude Test');
        $token = (string) $crawler->filter(sprintf('form[action="/admin/users/oauth-grants/%d/revoke"] input[name="_token"]', $grantId))->attr('value');

        $this->client->request('POST', '/admin/users/oauth-grants/' . $grantId . '/revoke', ['_token' => 'wrong']);
        self::assertResponseRedirects('/admin/users/' . $owner->getId() . '/edit');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertSame(1, $this->em->getRepository(OAuthGrant::class)->count([]));

        $this->client->request('POST', '/admin/users/oauth-grants/' . $grantId . '/revoke', ['_token' => $token]);
        self::assertResponseRedirects('/admin/users/' . $owner->getId() . '/edit');
        $this->assertFlash('success', 'oauth.connections.revoked');
        $this->em->clear();
        self::assertSame(0, $this->em->getRepository(OAuthGrant::class)->count([]));
    }

    public function testRegistrationValidatesRedirectUris(): void
    {
        foreach (['http://evil.example/cb', 'javascript:alert(1)', 'https://claude.example/cb#frag', 'not a url'] as $uri) {
            $this->register(['redirect_uris' => [$uri]]);
            self::assertResponseStatusCodeSame(400);
            self::assertSame('invalid_redirect_uri', $this->json()['error'], $uri);
        }

        $this->client->request('POST', '/oauth/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{nope');
        self::assertSame('invalid_client_metadata', $this->json()['error']);

        $ok = $this->register(['redirect_uris' => ['http://127.0.0.1:33418/callback', 'cursor://anysphere.cursor/oauth']]);
        self::assertCount(2, $ok['redirect_uris']);
    }

    public function testAdminsOnlyModeAndImpersonation(): void
    {
        $user  = $this->factory->user();
        $admin = $this->factory->admin();
        $this->factory->settings(['mcpAccess' => ExternalAccess::Admins]);
        $client = $this->register();

        $this->loginAs($user);
        $this->client->request('GET', $this->authorizeUrl($client['client_id']));
        self::assertResponseStatusCodeSame(403);
        self::assertSelectorTextContains('[data-testid="oauth-error"]', 'deaktiviert');

        $this->loginAs($admin);
        $this->client->request('GET', $this->authorizeUrl($client['client_id']) . '&_switch_user=' . urlencode((string) $user->getEmail()));
        $this->client->followRedirect();
        self::assertResponseStatusCodeSame(403);
    }

    public function testRefreshFailsOnceTheUserLostMcpAccess(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->consent($client['client_id']), 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);

        // Switched to "admins only" through the settings page by an admin
        $this->loginAs($this->factory->admin());
        $crawler = $this->client->request('GET', '/settings');
        $form    = $crawler->filter('form')->form();
        $form['settings[mcpAccess]'] = ExternalAccess::Admins->value;
        $this->client->submit($form);

        $this->token(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertSame('invalid_grant', $this->json()['error']);

        $this->mcpInitialize($tokens['access_token']);
        self::assertResponseStatusCodeSame(403);
    }

    public function testRevocationEndpoint(): void
    {
        $this->loginAs($this->factory->user());
        $client = $this->register();
        $tokens = $this->token(['grant_type' => 'authorization_code', 'code' => $this->consent($client['client_id']), 'client_id' => $client['client_id'], 'code_verifier' => $this->verifier]);

        $this->client->request('POST', '/oauth/revoke', ['token' => 'ttr_unknown', 'client_id' => $client['client_id']]);
        self::assertResponseIsSuccessful();
        self::assertSame(200, $this->mcpInitialize($tokens['access_token']));

        $this->client->request('POST', '/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $client['client_id']]);
        self::assertResponseIsSuccessful();
        self::assertSame(401, $this->mcpInitialize($tokens['access_token']));
    }

    /**
     * @param array<string,mixed> $metadata
     * @return array<string,mixed>
     */
    private function register(array $metadata = []): array
    {
        $this->client->request('POST', '/oauth/register', [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($metadata + [
            'client_name'                => 'Claude Test',
            'redirect_uris'              => [self::REDIRECT],
            'grant_types'                => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_method' => 'none',
        ], JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode() === 404 ? [] : $this->json();
    }

    private function registerFrom(string $ip): void
    {
        $this->client->request('POST', '/oauth/register', [], [], ['CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip], json_encode([
            'redirect_uris' => [self::REDIRECT], 'token_endpoint_auth_method' => 'none',
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string,string> $override
     */
    private function authorizeUrl(string $clientId, array $override = []): string
    {
        return '/oauth/authorize?' . http_build_query($override + [
            'response_type'         => 'code',
            'client_id'             => $clientId,
            'redirect_uri'          => self::REDIRECT,
            'state'                 => 'xyz',
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'scope'                 => 'read write',
            'resource'              => 'http://localhost/mcp',
        ]);
    }

    /**
     * Opens the consent page as the logged-in user, allows access and returns the code from the redirect.
     */
    private function consent(string $clientId, bool $allowWrite = true): string
    {
        $crawler = $this->client->request('GET', $this->authorizeUrl($clientId));
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Claude Test');
        self::assertSelectorTextContains('[data-testid="oauth-redirect-host"]', 'claude.example');

        $form = $crawler->filter('button[value="allow"]')->form();
        if (!$allowWrite) {
            $form['allow_write']->untick();
        }
        $this->client->submit($form);

        $location = (string) $this->client->getResponse()->headers->get('Location');
        self::assertStringStartsWith(self::REDIRECT . '?code=', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        self::assertSame('xyz', $query['state']);
        self::assertSame('http://localhost', $query['iss']);

        return $query['code'];
    }

    /**
     * @param array<string,string> $params
     * @return array<string,mixed>
     */
    private function token(array $params): array
    {
        $this->client->request('POST', '/oauth/token', $params);

        return $this->json();
    }

    /**
     * @return array<string,mixed>
     */
    private function getJson(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();

        return $this->json();
    }

    /**
     * @return array<string,mixed>
     */
    private function json(): array
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function mcpInitialize(string $accessToken): int
    {
        $this->client->request('POST', '/mcp', [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer ' . $accessToken,
            'HTTP_ACCEPT'        => 'application/json, text/event-stream',
            'CONTENT_TYPE'       => 'application/json',
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass(), 'clientInfo' => ['name' => 'test', 'version' => '1'],
        ]], JSON_THROW_ON_ERROR));

        return $this->client->getResponse()->getStatusCode();
    }

    /**
     * @return array<string,mixed> the structured result of get_status
     */
    private function mcpStatus(string $accessToken): array
    {
        self::assertSame(200, $this->mcpInitialize($accessToken), (string) $this->client->getResponse()->getContent());
        $session = $this->client->getResponse()->headers->get('Mcp-Session-Id');

        $this->client->request('POST', '/mcp', [], [], [
            'HTTP_AUTHORIZATION'        => 'Bearer ' . $accessToken,
            'HTTP_ACCEPT'               => 'application/json, text/event-stream',
            'HTTP_MCP_SESSION_ID'       => $session,
            'HTTP_MCP_PROTOCOL_VERSION' => '2025-06-18',
            'CONTENT_TYPE'              => 'application/json',
        ], json_encode(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => ['name' => 'get_status', 'arguments' => new \stdClass()]], JSON_THROW_ON_ERROR));

        return $this->json()['result']['structuredContent'];
    }
}
