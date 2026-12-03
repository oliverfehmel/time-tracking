<?php

namespace App\Tests\Security\OAuth;

use App\Entity\ExternalAccess;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Repository\OAuthAuthorizationCodeRepository;
use App\Security\OAuth\OAuthError;
use App\Security\OAuth\OAuthServer;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Lifetimes and rotation of the OAuth server (the HTTP flow is covered by OAuthFlowTest).
 */
final class OAuthServerTest extends DatabaseTestCase
{
    private OAuthServer $server;
    private User $user;
    private string $verifier;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
        $this->factory->settings(['mcpAccess' => ExternalAccess::Everyone]);
        $this->server   = $this->service(OAuthServer::class);
        $this->user     = $this->factory->user();
        $this->verifier = str_repeat('v', 50);
    }

    public function testExpiredCodeIsRejected(): void
    {
        [$client, $code] = $this->authorize();
        self::mockTime('2026-11-05 10:05:01');

        self::assertSame('invalid_grant', $this->catchError(fn() => $this->exchange($client, $code))->error);
    }

    public function testAccessTokenExpiresAfterAnHour(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);

        self::mockTime('2026-11-05 10:59:59');
        self::assertNotNull($this->server->findValidAccessToken($tokens['access_token']));

        self::mockTime('2026-11-05 11:00:00');
        self::assertNull($this->server->findValidAccessToken($tokens['access_token']));
        self::assertNull($this->server->findValidAccessToken('tt_not_an_oauth_token'));
    }

    public function testParallelRefreshWithinTheGracePeriodGetsTheSameCurrentToken(): void
    {
        [$client, $code] = $this->authorize();
        $first  = $this->exchange($client, $code);
        $second = $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]);
        self::assertNotSame($first['refresh_token'], $second['refresh_token']);

        // A parallel request with the old token gets a fresh access token and the same current refresh token,
        // so whichever response the client keeps stays valid
        self::mockTime('2026-11-05 10:00:09');
        $parallel = $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]);
        self::assertSame($second['refresh_token'], $parallel['refresh_token']);
        self::assertNotSame($second['access_token'], $parallel['access_token']);

        self::mockTime('2026-11-05 10:05:00');
        self::assertArrayHasKey('access_token', $this->server->refresh($client, ['refresh_token' => $second['refresh_token']]));
    }

    public function testReuseOfARotatedRefreshTokenRevokesTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $first  = $this->exchange($client, $code);
        $second = $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]);

        // After the grace period the old token can only be a copy (e.g. stolen): the whole connection is revoked
        self::mockTime('2026-11-05 10:00:11');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]))->error);
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $second['refresh_token']]))->error);
        self::assertNull($this->server->findValidAccessToken($second['access_token']));
    }

    public function testGracePeriodEndsExactlyTenSecondsAfterTheRotation(): void
    {
        [$client, $code] = $this->authorize();
        $first = $this->exchange($client, $code);
        $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]);

        self::mockTime('2026-11-05 10:00:10');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $first['refresh_token']]))->error);
        self::assertSame(0, $this->em->getRepository(OAuthGrant::class)->count([]), 'the connection is revoked');
    }

    public function testRefreshesWithinTheGracePeriodDoNotRotateAgain(): void
    {
        [$client, $code] = $this->authorize();
        $first   = $this->exchange($client, $code);
        $current = $this->server->refresh($client, ['refresh_token' => $first['refresh_token']])['refresh_token'];

        self::mockTime('2026-11-05 10:00:05');
        self::assertSame($current, $this->server->refresh($client, ['refresh_token' => $first['refresh_token']])['refresh_token']);
        self::assertSame($current, $this->server->refresh($client, ['refresh_token' => $first['refresh_token']])['refresh_token']);
        self::assertSame(2, $this->em->getRepository(OAuthGrant::class)->findOneBy([])->getRefreshTokenGeneration());

        // After the grace period, the current token keeps working and rotates normally
        self::mockTime('2026-11-05 10:01:00');
        self::assertNotSame($current, $this->server->refresh($client, ['refresh_token' => $current])['refresh_token']);
    }

    public function testRefreshTokenOfAnotherClientIsRejectedWithoutRevokingTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);

        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($this->client(), ['refresh_token' => $tokens['refresh_token']]))->error);
        self::assertArrayHasKey('access_token', $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token']]));
    }

    public function testValidlySignedFutureGenerationIsRejectedWithoutRevokingTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);
        $family = $this->em->getRepository(OAuthGrant::class)->findOneBy([])->getRefreshTokenFamily();
        $secret = (string) static::getContainer()->getParameter('kernel.secret');
        $sign   = static fn(int $generation): string => sprintf('ttr_%s.%d.%s', $family, $generation, hash_hmac('sha256', 'oauth-refresh:' . $family . ':' . $generation, $secret));
        // Signed exactly like the real tokens, so the rejection below comes from the generation, not the signature
        self::assertSame($tokens['refresh_token'], $sign(1));
        $future = $sign(5);

        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $future]))->error);
        self::assertArrayHasKey('access_token', $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token']]));
    }

    public function testRefreshRequiresAToken(): void
    {
        [$client] = $this->authorize();

        self::assertSame('invalid_request', $this->catchError(fn() => $this->server->refresh($client, []))->error);
        self::assertSame('invalid_request', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => '']))->error);
    }

    public function testReadOnlyConnectionCannotBeRefreshedIntoWriteAccess(): void
    {
        $client  = $this->client();
        $request = $this->server->validateAuthorizationRequest($this->params($client), ['http://localhost/mcp']);
        $tokens  = $this->exchange($client, $this->server->issueCode($request, $this->user, false));
        self::assertSame('read', $tokens['scope']);

        self::assertSame('invalid_scope', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token'], 'scope' => 'read write']))->error);

        $refreshed = $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token'], 'scope' => 'read']);
        self::assertSame('read', $refreshed['scope']);
        self::assertFalse($this->server->findValidAccessToken($refreshed['access_token'])->allowsWrite());
    }

    public function testRevokingAnAccessTokenKeepsTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);

        // Another client cannot revoke it
        $this->server->revoke($this->client(), $tokens['access_token']);
        self::assertNotNull($this->server->findValidAccessToken($tokens['access_token']));

        $this->server->revoke($client, $tokens['access_token']);
        self::assertNull($this->server->findValidAccessToken($tokens['access_token']));
        self::assertArrayHasKey('access_token', $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token']]));
    }

    public function testRefreshTokenCanOnlyBeRevokedByItsClient(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);

        $this->server->revoke($this->client(), $tokens['refresh_token']);
        self::assertSame(1, $this->em->getRepository(OAuthGrant::class)->count([]));

        $this->server->revoke($client, $tokens['refresh_token']);
        self::assertSame(0, $this->em->getRepository(OAuthGrant::class)->count([]));
        self::assertNull($this->server->findValidAccessToken($tokens['access_token']));
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function invalidRegistrations(): iterable
    {
        $uris = ['redirect_uris' => ['https://example.org/cb']];

        yield 'list instead of object'   => [[['https://example.org/cb']], 'invalid_client_metadata'];
        yield 'scalar body'              => ['client', 'invalid_client_metadata'];
        yield 'no redirect uris'         => [['client_name' => 'x'], 'invalid_redirect_uri'];
        yield 'empty redirect uris'      => [['redirect_uris' => []], 'invalid_redirect_uri'];
        yield 'redirect uris as object'  => [['redirect_uris' => ['a' => 'https://example.org/cb']], 'invalid_redirect_uri'];
        yield 'too many redirect uris'   => [['redirect_uris' => array_map(static fn(int $i) => 'https://example.org/cb' . $i, range(1, 11))], 'invalid_redirect_uri'];
        yield 'non-string redirect uri'  => [['redirect_uris' => [42]], 'invalid_redirect_uri'];
        yield 'plain http redirect uri'  => [['redirect_uris' => ['http://example.org/cb']], 'invalid_redirect_uri'];
        yield 'unknown auth method'      => [$uris + ['token_endpoint_auth_method' => 'private_key_jwt'], 'invalid_client_metadata'];
        yield 'implicit response type'   => [$uris + ['response_types' => ['token']], 'invalid_client_metadata'];
        yield 'without authorization code grant' => [$uris + ['grant_types' => ['refresh_token']], 'invalid_client_metadata'];
        yield 'unknown scope'            => [$uris + ['scope' => 'read admin'], 'invalid_client_metadata'];
    }

    #[DataProvider('invalidRegistrations')]
    public function testInvalidRegistrationsAreRejected(mixed $metadata, string $error): void
    {
        self::assertSame($error, $this->catchError(fn() => $this->server->register($metadata))->error);
        self::assertSame(0, $this->em->getRepository(OAuthClient::class)->count([]));
    }

    public function testRegistrationCleansTheClientName(): void
    {
        $response = $this->server->register(['redirect_uris' => ['https://example.org/cb', 'https://example.org/cb'], 'client_name' => "  Claude\u{0007}\nDesktop " . str_repeat('x', 200), 'scope' => 'read']);

        self::assertSame(100, mb_strlen($response['client_name']));
        self::assertStringStartsWith('Claude Desktop x', $response['client_name']);
        self::assertSame(['https://example.org/cb'], $response['redirect_uris'], 'duplicates are removed');
    }

    public function testReuseOfARefreshTokenSeveralGenerationsOldRevokesTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $stolen = $this->exchange($client, $code);

        // The thief rotates twice, so the stolen token is neither the current nor the previous one
        $second = $this->server->refresh($client, ['refresh_token' => $stolen['refresh_token']]);
        self::mockTime('2026-11-05 10:00:10');
        $third = $this->server->refresh($client, ['refresh_token' => $second['refresh_token']]);

        self::mockTime('2026-11-05 11:00:00');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $stolen['refresh_token']]))->error);
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $third['refresh_token']]))->error, 'the thief lost access, too');
        self::assertSame(0, $this->em->getRepository(OAuthGrant::class)->count([]));
    }

    public function testReuseOfAnOlderGenerationWithinTheGracePeriodRevokesTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $stolen = $this->exchange($client, $code);
        $second = $this->server->refresh($client, ['refresh_token' => $stolen['refresh_token']]);
        self::mockTime('2026-11-05 10:00:10');
        $third = $this->server->refresh($client, ['refresh_token' => $second['refresh_token']]);

        // Within the grace period of the newest rotation only the previous generation is accepted, not generation 1
        self::mockTime('2026-11-05 10:00:15');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $stolen['refresh_token']]))->error);
        self::assertSame(0, $this->em->getRepository(OAuthGrant::class)->count([]), 'the connection is revoked');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $third['refresh_token']]))->error);
    }

    public function testRefreshTokensAreSignedAndCarryNoSecretInTheDatabase(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);
        self::assertMatchesRegularExpression('/^ttr_[0-9a-f]{32}\.1\.[0-9a-f]{64}$/', $tokens['refresh_token']);

        [$family, , $signature] = explode('.', substr($tokens['refresh_token'], 4));
        $grant = $this->em->getRepository(OAuthGrant::class)->findOneBy([]);
        self::assertSame($family, $grant->getRefreshTokenFamily());

        // A forged generation or signature is not accepted and does not count as reuse
        foreach (['ttr_' . $family . '.2.' . $signature, 'ttr_' . $family . '.1.' . str_repeat('0', 64), 'ttr_garbage'] as $forged) {
            self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $forged]))->error);
        }
        self::assertArrayHasKey('access_token', $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token']]));
    }

    public function testAuthorizationCodeIsClaimedOnlyOnce(): void
    {
        [$client, $code] = $this->authorize();
        $stored = $this->em->getRepository(OAuthAuthorizationCode::class)->findOneBy([]);

        // Another request claimed the code between our read and our write
        self::assertTrue($this->service(OAuthAuthorizationCodeRepository::class)->claim($stored, new \DateTimeImmutable()));
        $this->em->clear();

        self::assertSame('invalid_grant', $this->catchError(fn() => $this->exchange($this->em->find(OAuthClient::class, $client->getId()), $code))->error);
    }

    public function testRefreshTokenExpiresAfter90DaysWithoutUse(): void
    {
        [$client, $code] = $this->authorize();
        $tokens = $this->exchange($client, $code);

        self::mockTime('2027-02-03 10:00:00');
        self::assertSame('invalid_grant', $this->catchError(fn() => $this->server->refresh($client, ['refresh_token' => $tokens['refresh_token']]))->error);
    }

    public function testReauthorizingTheSameClientReplacesTheConnection(): void
    {
        [$client, $code] = $this->authorize();
        $this->exchange($client, $code);
        [, $again] = $this->authorize($client);
        $this->exchange($client, $again);

        self::assertCount(1, $this->em->getRepository(OAuthGrant::class)->findBy(['user' => $this->user]));
    }

    public function testRegistrationDefaultsToAConfidentialClient(): void
    {
        $response = $this->server->register(['redirect_uris' => ['https://example.org/cb']]);

        self::assertSame('client_secret_basic', $response['token_endpoint_auth_method']);
        self::assertSame(['authorization_code', 'refresh_token'], $response['grant_types'], 'refresh tokens are always issued');
        self::assertStringStartsWith('tts_', $response['client_secret']);
        self::assertSame('', $response['client_name']);
        self::assertSame('invalid_client_metadata', $this->catchError(fn() => $this->server->register(['redirect_uris' => ['https://example.org/cb'], 'grant_types' => ['client_credentials']]))->error);
        self::assertSame('invalid_client_metadata', $this->catchError(fn() => $this->server->register(['redirect_uris' => ['https://example.org/cb'], 'grant_types' => ['authorization_code', ['x']]]))->error);
    }

    public function testResourceParameterMustNameThisServer(): void
    {
        $client = $this->client();

        self::assertSame('invalid_target', $this->catchError(
            fn() => $this->server->validateAuthorizationRequest($this->params($client) + ['resource' => 'https://other.example/mcp'], ['http://localhost/mcp']),
        )->error);

        $request = $this->server->validateAuthorizationRequest($this->params($client) + ['resource' => 'http://localhost/mcp/'], ['http://localhost/mcp']);
        self::assertSame('http://localhost/mcp/', $request->resource);
    }

    public function testRedirectUrisRegisteredUnderOlderRulesAreRejected(): void
    {
        $client = new OAuthClient(clientId: 'legacy', name: 'Legacy', redirectUris: ['https://evil.com\.claude.ai/cb'], createdAt: new \DateTimeImmutable());
        $this->em->persist($client);
        $this->em->flush();

        self::assertSame('invalid_request', $this->catchError(fn() => $this->server->validateAuthorizationRequest($this->params($client), ['http://localhost/mcp']))->error);
    }

    public function testPurgeRemovesExpiredDataAndAbandonedRegistrations(): void
    {
        $abandoned = $this->client();
        [$client, $code] = $this->authorize();
        $this->exchange($client, $code);

        self::mockTime('2027-03-01 10:00:00');
        $deleted = $this->server->purge();

        self::assertSame(['codes' => 1, 'accessTokens' => 1, 'grants' => 1, 'clients' => 1], $deleted);
        $this->em->clear();
        self::assertNull($this->em->find(OAuthClient::class, $abandoned->getId()));
        self::assertNotNull($this->em->find(OAuthClient::class, $client->getId()), 'used clients are kept');
    }

    private function client(): OAuthClient
    {
        $response = $this->server->register(['redirect_uris' => ['https://example.org/cb'], 'token_endpoint_auth_method' => 'none']);

        return $this->em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $response['client_id']]);
    }

    /**
     * @return array<string,string>
     */
    private function params(OAuthClient $client): array
    {
        return [
            'response_type'         => 'code',
            'client_id'             => $client->getClientId(),
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $this->verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
    }

    /**
     * @return array{OAuthClient, string}
     */
    private function authorize(?OAuthClient $client = null): array
    {
        $client ??= $this->client();
        $request  = $this->server->validateAuthorizationRequest($this->params($client), ['http://localhost/mcp']);

        return [$client, $this->server->issueCode($request, $this->user, true)];
    }

    /**
     * @return array<string,int|string>
     */
    private function exchange(OAuthClient $client, string $code): array
    {
        return $this->server->exchangeCode($client, ['code' => $code, 'code_verifier' => $this->verifier]);
    }

    private function catchError(callable $fn): OAuthError
    {
        try {
            $fn();
        } catch (OAuthError $error) {
            return $error;
        }

        self::fail('Expected an OAuthError');
    }
}
