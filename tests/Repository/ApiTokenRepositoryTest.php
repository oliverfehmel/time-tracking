<?php

namespace App\Tests\Repository;

use App\Entity\ApiToken;
use App\Entity\User;
use App\Repository\ApiTokenRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class ApiTokenRepositoryTest extends DatabaseTestCase
{
    private ApiTokenRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(ApiToken::class);
    }

    public function testLookupByHashLoadsTheOwner(): void
    {
        $user  = $this->factory->user();
        $token = $this->token($user, 'a', '2026-11-01 08:00');
        $this->token($user, 'b', '2026-11-01 08:00');
        $this->em->clear();

        $found = $this->repo->findOneByHash(hash('sha256', 'a'));

        self::assertSame($token->getId(), $found?->getId());
        self::assertSame($user->getEmail(), $found->getUser()->getEmail());
        self::assertNull($this->repo->findOneByHash(hash('sha256', 'unknown')));
        self::assertNull($this->repo->findOneByHash('a'), 'only the hash matches, never the plain token');
    }

    public function testExpiredTokenIsStillFoundSoTheHandlerCanRejectIt(): void
    {
        $token = $this->token($this->factory->user(), 'expired', '2026-01-01 08:00', '2026-02-01 08:00');

        $found = $this->repo->findOneByHash(hash('sha256', 'expired'));

        self::assertSame($token, $found);
        self::assertTrue($found->isExpired(new DateTimeImmutable('2026-11-01')));
    }

    public function testTokensOfAUserAreNewestFirst(): void
    {
        $user   = $this->factory->user();
        $middle = $this->token($user, 'middle', '2026-10-15 08:00');
        $old    = $this->token($user, 'old', '2026-10-01 08:00'); // saved later, but older
        $first  = $this->token($user, 'first', '2026-11-01 08:00');
        $second = $this->token($user, 'second', '2026-11-01 08:00'); // same second: the later one first
        $this->token($this->factory->user(), 'foreign', '2026-11-02 08:00');

        self::assertSame([$second, $first, $middle, $old], $this->repo->findForUser($user));
    }

    private function token(User $user, string $plain, string $createdAt, ?string $expiresAt = null): ApiToken
    {
        return $this->factory->save(new ApiToken(
            user: $user,
            name: $plain,
            tokenHash: hash('sha256', $plain),
            tokenPrefix: 'tt_' . substr(md5($plain), 0, 8),
            scope: ApiToken::SCOPE_READ,
            createdAt: new DateTimeImmutable($createdAt),
            expiresAt: $expiresAt !== null ? new DateTimeImmutable($expiresAt) : null,
        ));
    }
}
