<?php

namespace App\Tests\Security;

use App\Entity\ApiToken;
use App\Entity\ExternalAccess;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthClient;
use App\Security\ApiTokenHandler;
use App\Security\ApiTokenManager;
use App\Security\BearerCredential;
use App\Security\McpTokenHandler;
use App\Security\OAuth\OAuthServer;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * Resolution of the bearer tokens the `mcp` firewall accepts: OAuth access tokens and personal API tokens.
 */
final class McpTokenHandlerTest extends DatabaseTestCase
{
    private McpTokenHandler $handler;
    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
        $this->request = Request::create('/mcp', 'POST');
        $requests      = $this->service(RequestStack::class);
        $requests->push($this->request);
        // Inlined into the firewall, so it is built from its (shared) dependencies
        $this->handler = new McpTokenHandler($this->service(ApiTokenHandler::class), $this->service(OAuthServer::class), $requests);
    }

    public function testOAuthAccessTokenResolvesTheOwnerOfTheConnection(): void
    {
        $user  = $this->factory->user();
        $grant = $this->factory->oauthGrant($user, ApiToken::SCOPE_READ);
        $plain = $this->factory->oauthAccessToken($grant, new DateTimeImmutable('2026-11-05 11:00:00'));

        $badge = $this->handler->getUserBadgeFrom($plain);

        self::assertSame($user, $badge->getUser());
        $credential = $this->request->attributes->get(BearerCredential::REQUEST_ATTRIBUTE);
        self::assertInstanceOf(OAuthAccessToken::class, $credential);
        self::assertSame($grant, $credential->getGrant());
        self::assertFalse($credential->allowsWrite(), 'the scope of the connection applies');
    }

    public function testPersonalApiTokenIsAccepted(): void
    {
        $user            = $this->factory->user();
        [$token, $plain] = $this->service(ApiTokenManager::class)->create($user, 'Claude Code', ApiToken::SCOPE_READ_WRITE, null);

        self::assertSame($user, $this->handler->getUserBadgeFrom($plain)->getUser());
        self::assertSame($token, $this->request->attributes->get(BearerCredential::REQUEST_ATTRIBUTE));
        self::assertNotNull($token->getLastUsedAt());
    }

    public function testExpiredOAuthAccessTokenIsRejected(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $plain = $this->factory->oauthAccessToken($grant, new DateTimeImmutable('2026-11-05 10:00:00'));

        $this->assertRejectedWithoutCredential($plain);
    }

    public function testTokensOfARevokedConnectionAreRejected(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $plain = $this->factory->oauthAccessToken($grant, new DateTimeImmutable('2026-11-05 11:00:00'));
        $this->service(OAuthServer::class)->revokeGrant($grant);
        $this->em->clear();

        $this->expectException(BadCredentialsException::class);
        $this->handler->getUserBadgeFrom($plain);
    }

    public function testExpiredAndRevokedApiTokensAreRejected(): void
    {
        $manager           = $this->service(ApiTokenManager::class);
        [, $expiring]      = $manager->create($this->factory->user(), 'a', ApiToken::SCOPE_READ_WRITE, 30);
        [$revoked, $plain] = $manager->create($this->factory->user(), 'b', ApiToken::SCOPE_READ_WRITE, null);
        $manager->revoke($revoked);

        self::mockTime('2026-12-05 10:00:00');
        foreach ([$expiring, $plain] as $token) {
            try {
                $this->handler->getUserBadgeFrom($token);
                self::fail('Token was accepted');
            } catch (BadCredentialsException) {
                self::assertFalse($this->request->attributes->has(BearerCredential::REQUEST_ATTRIBUTE));
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'unknown oauth token' => ['tto_' . str_repeat('0', 64)];
        yield 'unknown api token'   => ['tt_' . str_repeat('0', 64)];
        yield 'refresh token'       => ['ttr_' . str_repeat('0', 32) . '.1.' . str_repeat('0', 64)];
        yield 'garbage'             => ['Basic dXNlcjpwYXNz'];
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidTokensAreRejected(string $plain): void
    {
        $this->assertRejectedWithoutCredential($plain);
    }

    private function assertRejectedWithoutCredential(string $plain): void
    {
        try {
            $this->handler->getUserBadgeFrom($plain);
            self::fail('the token was accepted');
        } catch (BadCredentialsException) {
        }
        self::assertFalse($this->request->attributes->has(BearerCredential::REQUEST_ATTRIBUTE), 'no credential on the request');
    }

    public function testRefreshTokenIsNoAccessToken(): void
    {
        $server = $this->service(OAuthServer::class);
        $this->factory->settings(['mcpAccess' => ExternalAccess::Everyone]);
        $verifier = str_repeat('v', 50);
        $client   = $server->register(['redirect_uris' => ['https://example.org/cb'], 'token_endpoint_auth_method' => 'none']);
        $client   = $this->em->getRepository(OAuthClient::class)->findOneBy(['clientId' => $client['client_id']]);
        $request  = $server->validateAuthorizationRequest([
            'response_type'         => 'code',
            'client_id'             => $client->getClientId(),
            'code_challenge'        => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], ['http://localhost/mcp']);
        $tokens = $server->exchangeCode($client, ['code' => $server->issueCode($request, $this->factory->user(), true), 'code_verifier' => $verifier]);

        $this->handler->getUserBadgeFrom($tokens['access_token']);
        $this->request->attributes->remove(BearerCredential::REQUEST_ATTRIBUTE);

        $this->assertRejectedWithoutCredential($tokens['refresh_token']);
    }

    public function testConnectionUsageIsRecordedAtMostOncePerMinute(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $plain = $this->factory->oauthAccessToken($grant, new DateTimeImmutable('2026-11-05 11:00:00'));

        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:00:00', $this->storedLastUsedAt($grant->getId()));

        self::mockTime('2026-11-05 10:00:59');
        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:00:00', $this->storedLastUsedAt($grant->getId()));

        self::mockTime('2026-11-05 10:01:00');
        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:01:00', $this->storedLastUsedAt($grant->getId()));
    }

    private function storedLastUsedAt(int $grantId): ?string
    {
        $value = $this->em->getConnection()->fetchOne('SELECT last_used_at FROM oauth_grant WHERE id = ?', [$grantId]);

        return $value === false || $value === null ? null : new DateTimeImmutable($value)->format('Y-m-d H:i:s');
    }
}
