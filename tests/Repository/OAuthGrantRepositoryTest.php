<?php

namespace App\Tests\Repository;

use App\Entity\ApiToken;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Repository\OAuthGrantRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use ReflectionProperty;

final class OAuthGrantRepositoryTest extends DatabaseTestCase
{
    private OAuthGrantRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(OAuthGrant::class);
    }

    public function testLookupByRefreshTokenFamily(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user(), clientName: 'Claude');
        $this->factory->oauthGrant($this->factory->user());
        $this->em->clear();

        $found = $this->repo->findOneByRefreshTokenFamily($grant->getRefreshTokenFamily());

        self::assertSame($grant->getId(), $found?->getId());
        self::assertSame('Claude', $found->getClient()->getName());
        self::assertNull($this->repo->findOneByRefreshTokenFamily(str_repeat('0', 32)));
    }

    public function testConnectedAppsOfAUserAreNewestFirst(): void
    {
        $user   = $this->factory->user();
        $middle = $this->grant($user, '2026-10-15 08:00');
        $old    = $this->grant($user, '2026-10-01 08:00'); // saved later, but older
        $first  = $this->grant($user, '2026-11-01 08:00');
        $second = $this->grant($user, '2026-11-01 08:00'); // same second: the later one first
        $this->grant($this->factory->user(), '2026-11-02 08:00');

        self::assertSame([$second, $first, $middle, $old], $this->repo->findForUser($user));
    }

    public function testDeletesTheConnectionOfOneUserAndClientOnly(): void
    {
        $user  = $this->factory->user();
        $grant = $this->factory->oauthGrant($user);
        $other = $this->factory->oauthGrant($this->factory->user());
        $mine  = $this->factory->oauthGrant($user);

        self::assertSame(1, $this->repo->deleteForUserAndClient($user, $grant->getClient()));
        self::assertSame(0, $this->repo->deleteForUserAndClient($user, $other->getClient()));

        $this->em->clear();
        self::assertNull($this->em->find(OAuthGrant::class, $grant->getId()));
        self::assertNotNull($this->em->find(OAuthGrant::class, $other->getId()));
        self::assertNotNull($this->em->find(OAuthGrant::class, $mine->getId()));
    }

    public function testDeletingExpiredConnectionsAlsoDeletesTheirAccessTokens(): void
    {
        $expired = $this->grant($this->factory->user(), '2026-08-01 08:00', '2026-11-05 10:00');
        $valid   = $this->grant($this->factory->user(), '2026-08-01 08:00', '2026-11-05 10:00:01');
        $token   = $this->factory->save(new OAuthAccessToken($expired, hash('sha256', 'token'), new DateTimeImmutable('2026-11-05 11:00')));

        self::assertSame(1, $this->repo->deleteExpired(new DateTimeImmutable('2026-11-05 10:00')));

        $this->em->clear();
        self::assertNull($this->em->find(OAuthGrant::class, $expired->getId()));
        self::assertNull($this->em->find(OAuthAccessToken::class, $token->getId()), 'ON DELETE CASCADE');
        self::assertNotNull($this->em->find(OAuthGrant::class, $valid->getId()));
    }

    private function grant(User $user, string $createdAt, string $refreshTokenExpiresAt = '2027-01-01 00:00'): OAuthGrant
    {
        $grant = $this->factory->oauthGrant($user, ApiToken::SCOPE_READ);
        new ReflectionProperty(OAuthGrant::class, 'createdAt')->setValue($grant, new DateTimeImmutable($createdAt));
        new ReflectionProperty(OAuthGrant::class, 'refreshTokenExpiresAt')->setValue($grant, new DateTimeImmutable($refreshTokenExpiresAt));
        $this->em->flush();

        return $grant;
    }
}
