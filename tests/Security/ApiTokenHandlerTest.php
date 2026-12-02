<?php

namespace App\Tests\Security;

use App\Entity\ApiToken;
use App\Security\ApiTokenHandler;
use App\Security\ApiTokenManager;
use App\Security\BearerCredential;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/**
 * Resolution of personal API tokens (`tt_…`) by the `api` firewall (the HTTP side is covered by AuthenticationTest).
 */
final class ApiTokenHandlerTest extends DatabaseTestCase
{
    private ApiTokenHandler $handler;
    private Request $request;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
        $this->handler = $this->service(ApiTokenHandler::class);
        $this->request = Request::create('/api/v1/me');
        $this->service(RequestStack::class)->push($this->request);
    }

    public function testValidTokenResolvesItsOwnerAndExposesTheCredential(): void
    {
        $user            = $this->factory->user();
        [$token, $plain] = $this->manager()->create($user, 'cli', ApiToken::SCOPE_READ, null);

        $badge = $this->handler->getUserBadgeFrom($plain);

        self::assertSame($user->getUserIdentifier(), $badge->getUserIdentifier());
        self::assertSame($user, $badge->getUser());
        self::assertSame($token, $this->request->attributes->get(BearerCredential::REQUEST_ATTRIBUTE));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidTokens(): iterable
    {
        yield 'unknown token'        => ['tt_' . str_repeat('0', 64)];
        yield 'without prefix'       => [str_repeat('a', 67)];
        yield 'oauth access token'   => ['tto_' . str_repeat('0', 64)];
        yield 'oauth refresh token'  => ['ttr_' . str_repeat('0', 32) . '.1.' . str_repeat('0', 64)];
        yield 'empty'                => [''];
    }

    #[DataProvider('invalidTokens')]
    public function testInvalidTokensAreRejected(string $plain): void
    {
        $this->expectException(BadCredentialsException::class);
        $this->handler->getUserBadgeFrom($plain);
    }

    public function testValidOAuthAccessTokenIsNoApiToken(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $plain = $this->factory->oauthAccessToken($grant, new DateTimeImmutable('2026-11-05 11:00:00'));

        $this->expectException(BadCredentialsException::class);
        $this->handler->getUserBadgeFrom($plain);
    }

    public function testTokenExpiresExactlyAtItsExpiryTime(): void
    {
        [, $plain] = $this->manager()->create($this->factory->user(), 'cli', ApiToken::SCOPE_READ_WRITE, 30);

        self::mockTime('2026-12-05 09:59:59');
        $this->handler->getUserBadgeFrom($plain);

        self::mockTime('2026-12-05 10:00:00');
        $this->expectException(BadCredentialsException::class);
        $this->handler->getUserBadgeFrom($plain);
    }

    public function testRevokedTokenIsRejected(): void
    {
        [$token, $plain] = $this->manager()->create($this->factory->user(), 'cli', ApiToken::SCOPE_READ_WRITE, null);
        $this->manager()->revoke($token);

        $this->expectException(BadCredentialsException::class);
        $this->handler->getUserBadgeFrom($plain);
    }

    public function testRejectedTokenDoesNotExposeACredential(): void
    {
        try {
            $this->handler->getUserBadgeFrom('tt_' . str_repeat('0', 64));
        } catch (BadCredentialsException) {
        }

        self::assertFalse($this->request->attributes->has(BearerCredential::REQUEST_ATTRIBUTE));
    }

    public function testLastUsedAtIsWrittenAtMostOncePerMinute(): void
    {
        [$token, $plain] = $this->manager()->create($this->factory->user(), 'cli', ApiToken::SCOPE_READ_WRITE, null);
        self::assertNull($token->getLastUsedAt());

        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:00:00', $this->storedLastUsedAt($token));

        self::mockTime('2026-11-05 10:00:59');
        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:00:00', $this->storedLastUsedAt($token), 'within a minute nothing is written');

        self::mockTime('2026-11-05 10:01:00');
        $this->handler->getUserBadgeFrom($plain);
        self::assertSame('2026-11-05 10:01:00', $this->storedLastUsedAt($token));
    }

    private function manager(): ApiTokenManager
    {
        return $this->service(ApiTokenManager::class);
    }

    /**
     * lastUsedAt as stored in the database (the handler flushes it itself).
     */
    private function storedLastUsedAt(ApiToken $token): ?string
    {
        $value = $this->em->getConnection()->fetchOne('SELECT last_used_at FROM api_token WHERE id = ?', [$token->getId()]);

        return $value === false || $value === null ? null : new DateTimeImmutable($value)->format('Y-m-d H:i:s');
    }
}
