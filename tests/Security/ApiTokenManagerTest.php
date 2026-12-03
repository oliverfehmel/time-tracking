<?php

namespace App\Tests\Security;

use App\Entity\ApiToken;
use App\Security\ApiTokenManager;
use App\Tests\Support\DatabaseTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Creating and revoking personal API tokens. That impersonating admins cannot create tokens is enforced by the
 * profile page (ApiTokenControllerTest::testImpersonatingAdminCannotCreateTokens).
 */
final class ApiTokenManagerTest extends DatabaseTestCase
{
    private ApiTokenManager $manager;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
        $this->manager = $this->service(ApiTokenManager::class);
    }

    public function testCreateStoresOnlyTheHashAndADisplayPrefix(): void
    {
        $user            = $this->factory->user();
        [$token, $plain] = $this->manager->create($user, '  Laptop script  ', ApiToken::SCOPE_READ, 90);

        self::assertMatchesRegularExpression('/^tt_[0-9a-f]{64}$/', $plain);
        self::assertSame(hash('sha256', $plain), $token->getTokenHash());
        self::assertSame(substr($plain, 0, 11), $token->getTokenPrefix());
        self::assertSame('Laptop script', $token->getName());
        self::assertSame($user, $token->getUser());
        self::assertSame('2026-11-05 10:00:00', $token->getCreatedAt()->format('Y-m-d H:i:s'));
        self::assertSame('2027-02-03 10:00:00', $token->getExpiresAt()?->format('Y-m-d H:i:s'));
        self::assertNull($token->getLastUsedAt());

        // Nothing in the stored row reveals the plain token beyond the prefix
        $row = $this->em->getConnection()->fetchAssociative('SELECT * FROM api_token WHERE id = ?', [$token->getId()]);
        foreach ($row as $column => $value) {
            self::assertStringNotContainsString(substr($plain, 11), (string) $value, sprintf('column %s', $column));
        }
    }

    public function testEveryTokenIsUnique(): void
    {
        $user       = $this->factory->user();
        [, $first]  = $this->manager->create($user, 'a', ApiToken::SCOPE_READ, null);
        [, $second] = $this->manager->create($user, 'a', ApiToken::SCOPE_READ, null);

        self::assertNotSame($first, $second);
    }

    public function testTokenWithoutValidityNeverExpires(): void
    {
        [$token] = $this->manager->create($this->factory->user(), 'cli', ApiToken::SCOPE_READ_WRITE, null);

        self::assertNull($token->getExpiresAt());
        self::assertFalse($token->isExpired(new \DateTimeImmutable('2100-01-01')));
    }

    /**
     * @return iterable<string, array{string, int|null}>
     */
    public static function invalidOptions(): iterable
    {
        yield 'unknown scope'        => ['admin', 30];
        yield 'empty scope'          => ['', 30];
        yield 'unsupported validity' => [ApiToken::SCOPE_READ, 7];
        yield 'zero days'            => [ApiToken::SCOPE_READ, 0];
    }

    #[DataProvider('invalidOptions')]
    public function testCreateRejectsUnsupportedOptions(string $scope, ?int $validityDays): void
    {
        try {
            $this->manager->create($this->factory->user(), 'cli', $scope, $validityDays);
            self::fail('Token was created');
        } catch (InvalidArgumentException) {
            self::assertSame(0, $this->em->getRepository(ApiToken::class)->count([]));
        }
    }

    public function testRevokeDeletesOnlyThatToken(): void
    {
        $user      = $this->factory->user();
        [$revoked] = $this->manager->create($user, 'old', ApiToken::SCOPE_READ, null);
        [$kept]    = $this->manager->create($user, 'new', ApiToken::SCOPE_READ, null);
        $revokedId = $revoked->getId();

        $this->manager->revoke($revoked);
        $this->em->clear();

        self::assertNull($this->em->find(ApiToken::class, $revokedId));
        self::assertNotNull($this->em->find(ApiToken::class, $kept->getId()));
    }
}
