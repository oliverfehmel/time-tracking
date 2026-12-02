<?php

namespace App\Tests\Security;

use App\Entity\ApiToken;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Security\BearerCredential;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Both kinds of bearer tokens decide by their scope whether they may change data.
 */
final class BearerCredentialTest extends TestCase
{
    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function scopes(): iterable
    {
        yield 'read'       => [ApiToken::SCOPE_READ, false];
        yield 'read_write' => [ApiToken::SCOPE_READ_WRITE, true];
        yield 'unknown'    => ['write', false];
    }

    #[DataProvider('scopes')]
    public function testApiTokenAllowsWriteOnlyWithReadWriteScope(string $scope, bool $allowsWrite): void
    {
        $token = new ApiToken(new User(), 'cli', str_repeat('a', 64), 'tt_aaaaaaaa', $scope, new DateTimeImmutable());

        self::assertInstanceOf(BearerCredential::class, $token);
        self::assertSame($allowsWrite, $token->allowsWrite());
    }

    #[DataProvider('scopes')]
    public function testOAuthAccessTokenFollowsTheScopeOfItsConnection(string $scope, bool $allowsWrite): void
    {
        $now    = new DateTimeImmutable();
        $client = new OAuthClient('client', 'Client', ['https://example.org/cb'], $now);
        $grant  = new OAuthGrant(new User(), $client, $scope, str_repeat('f', 32), $now->modify('+90 days'), $now);
        $token  = new OAuthAccessToken($grant, str_repeat('a', 64), $now->modify('+1 hour'));

        self::assertInstanceOf(BearerCredential::class, $token);
        self::assertSame($allowsWrite, $token->allowsWrite());
    }
}
