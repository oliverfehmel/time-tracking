<?php

namespace App\Tests\Repository;

use App\Entity\ApiToken;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\User;
use App\Repository\OAuthAuthorizationCodeRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class OAuthAuthorizationCodeRepositoryTest extends DatabaseTestCase
{
    private OAuthAuthorizationCodeRepository $repo;
    private User $user;
    private OAuthClient $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo   = $this->em->getRepository(OAuthAuthorizationCode::class);
        $this->user   = $this->factory->user();
        $this->client = $this->factory->oauthGrant($this->user)->getClient();
    }

    public function testLookupByHash(): void
    {
        $code = $this->code('abc', '2026-11-05 10:05');
        $this->em->clear();

        $found = $this->repo->findOneByHash(hash('sha256', 'abc'));

        self::assertSame($code->getId(), $found?->getId());
        self::assertSame($this->client->getClientId(), $found->getClient()->getClientId());
        self::assertSame($this->user->getId(), $found->getUser()->getId());
        self::assertNull($this->repo->findOneByHash(hash('sha256', 'abd')));
    }

    public function testCodeCanBeClaimedOnlyOnce(): void
    {
        $code = $this->code('abc', '2026-11-05 10:05');
        $this->code('def', '2026-11-05 10:05');
        $now  = new DateTimeImmutable('2026-11-05 10:01');

        self::assertTrue($this->repo->claim($code, $now));
        self::assertFalse($this->repo->claim($code, $now), 'a second request (replay or race) loses');

        $this->em->clear();
        self::assertTrue($this->repo->findOneByHash(hash('sha256', 'abc'))->isUsed());
        self::assertFalse($this->repo->findOneByHash(hash('sha256', 'def'))->isUsed(), 'claiming one code leaves the others alone');
        self::assertTrue($this->repo->claim($this->repo->findOneByHash(hash('sha256', 'def')), $now));
    }

    public function testDeletesCodesExpiredBeforeTheGivenTime(): void
    {
        $this->code('old', '2026-11-04 09:00');
        $this->code('boundary', '2026-11-04 10:00');
        $this->code('recent', '2026-11-04 10:00:01');

        self::assertSame(2, $this->repo->deleteExpiredBefore(new DateTimeImmutable('2026-11-04 10:00')));
        self::assertNotNull($this->repo->findOneByHash(hash('sha256', 'recent')), 'kept a while so that a replay is still recognised');
    }

    private function code(string $plain, string $expiresAt): OAuthAuthorizationCode
    {
        return $this->factory->save(new OAuthAuthorizationCode(
            client: $this->client,
            user: $this->user,
            codeHash: hash('sha256', $plain),
            redirectUri: 'https://client.example.test/callback',
            codeChallenge: str_repeat('c', 43),
            scope: ApiToken::SCOPE_READ_WRITE,
            expiresAt: new DateTimeImmutable($expiresAt),
        ));
    }
}
