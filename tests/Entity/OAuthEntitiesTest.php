<?php

namespace App\Tests\Entity;

use App\Entity\ApiToken;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Expiry, grace period and single use of the OAuth records (the HTTP flow is covered by OAuthFlowTest).
 */
final class OAuthEntitiesTest extends TestCase
{
    private const string NOW = '2030-06-03 12:00:00';

    public function testAccessTokenExpiresAtItsExpiryTime(): void
    {
        $token = new OAuthAccessToken($this->grant(ApiToken::SCOPE_READ), 'hash', $this->at('+1 hour'));

        self::assertFalse($token->isExpired($this->at('+59 minutes')));
        self::assertTrue($token->isExpired($this->at('+1 hour')));
        self::assertFalse($token->allowsWrite(), 'scope comes from the grant');
        self::assertTrue(new OAuthAccessToken($this->grant(ApiToken::SCOPE_READ_WRITE), 'hash', $this->at('+1 hour'))->allowsWrite());
    }

    /**
     * Single use itself is enforced by OAuthServer (OAuthFlowTest); the entity records the use and the grant.
     */
    public function testAuthorizationCodeExpiresAndRecordsItsUse(): void
    {
        $code = new OAuthAuthorizationCode(
            $this->client(),
            new User(),
            'hash',
            'https://client.example.test/cb',
            'challenge',
            ApiToken::SCOPE_READ,
            $this->at('+5 minutes'),
        );

        self::assertFalse($code->isExpired($this->at('+4 minutes')));
        self::assertTrue($code->isExpired($this->at('+5 minutes')));
        self::assertFalse($code->isUsed());
        self::assertNull($code->getGrant());

        // The grant is needed to revoke the connection when the code is used a second time
        $grant = $this->grant(ApiToken::SCOPE_READ);
        $code->markUsed($grant, $this->at());
        self::assertTrue($code->isUsed());
        self::assertSame($grant, $code->getGrant());
    }

    public function testRefreshRotationOpensAGracePeriodForThePreviousGeneration(): void
    {
        $grant = $this->grant(ApiToken::SCOPE_READ);
        self::assertSame(1, $grant->getRefreshTokenGeneration());
        self::assertFalse($grant->isPreviousGenerationInGracePeriod($this->at()), 'no previous generation yet');

        $grant->rotateRefreshToken($this->at('+30 days'), $this->at('+30 seconds'));

        self::assertSame(2, $grant->getRefreshTokenGeneration());
        self::assertTrue($grant->isPreviousGenerationInGracePeriod($this->at('+29 seconds')));
        self::assertFalse($grant->isPreviousGenerationInGracePeriod($this->at('+30 seconds')));
        self::assertFalse($grant->isExpired($this->at('+29 days')));
        self::assertTrue($grant->isExpired($this->at('+30 days')));
    }

    public function testGrantRecordsUseAtMostOncePerMinute(): void
    {
        $grant = $this->grant(ApiToken::SCOPE_READ);

        self::assertTrue($grant->markUsed($this->at()));
        self::assertFalse($grant->markUsed($this->at('+59 seconds')));
        self::assertTrue($grant->markUsed($this->at('+60 seconds')));
    }

    public function testClientWithSecretIsConfidential(): void
    {
        self::assertFalse($this->client()->isConfidential());
        self::assertTrue(new OAuthClient('id', 'Name', ['https://a.test/cb'], $this->at(), 'secret-hash')->isConfidential());
    }

    private function grant(string $scope): OAuthGrant
    {
        return new OAuthGrant(new User(), $this->client(), $scope, str_repeat('a', 32), $this->at('+30 days'), $this->at());
    }

    private function client(): OAuthClient
    {
        return new OAuthClient('client', 'Client', ['https://client.example.test/cb'], $this->at());
    }

    private function at(string $modifier = '+0 seconds'): DateTimeImmutable
    {
        return new DateTimeImmutable(self::NOW)->modify($modifier);
    }
}
