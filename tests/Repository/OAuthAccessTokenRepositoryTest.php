<?php

namespace App\Tests\Repository;

use App\Entity\OAuthAccessToken;
use App\Entity\OAuthGrant;
use App\Repository\OAuthAccessTokenRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class OAuthAccessTokenRepositoryTest extends DatabaseTestCase
{
    private OAuthAccessTokenRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(OAuthAccessToken::class);
    }

    public function testLookupByHashLoadsGrantUserAndClient(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user(), clientName: 'Claude');
        $token = $this->token($grant, 'plain', '2026-11-05 11:00');
        $this->em->clear();

        $found = $this->repo->findOneByHash(hash('sha256', 'plain'));

        self::assertSame($token->getId(), $found?->getId());
        self::assertSame('Claude', $found->getGrant()->getClient()->getName());
        self::assertSame($grant->getUser()->getId(), $found->getGrant()->getUser()->getId());
        self::assertNull($this->repo->findOneByHash(hash('sha256', 'other')));
    }

    public function testDeletesTokensExpiredUpToNow(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $this->token($grant, 'old', '2026-11-05 09:00');
        $this->token($grant, 'just', '2026-11-05 10:00');
        $valid = $this->token($grant, 'valid', '2026-11-05 10:00:01');

        self::assertSame(2, $this->repo->deleteExpired(new DateTimeImmutable('2026-11-05 10:00')));

        $this->em->clear();
        self::assertSame([$valid->getId()], array_map(static fn(OAuthAccessToken $t) => $t->getId(), $this->repo->findAll()));
    }

    public function testDeletesOnlyTheExpiredTokensOfOneGrant(): void
    {
        $grant = $this->factory->oauthGrant($this->factory->user());
        $other = $this->factory->oauthGrant($this->factory->user());
        $this->token($grant, 'mine', '2026-11-05 09:00');
        $this->token($other, 'theirs', '2026-11-05 09:00');

        self::assertSame(1, $this->repo->deleteExpired(new DateTimeImmutable('2026-11-05 10:00'), $grant));
        self::assertNotNull($this->repo->findOneByHash(hash('sha256', 'theirs')));
    }

    private function token(OAuthGrant $grant, string $plain, string $expiresAt): OAuthAccessToken
    {
        return $this->factory->save(new OAuthAccessToken($grant, hash('sha256', $plain), new DateTimeImmutable($expiresAt)));
    }
}
