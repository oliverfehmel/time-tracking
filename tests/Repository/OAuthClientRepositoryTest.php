<?php

namespace App\Tests\Repository;

use App\Entity\ApiToken;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Repository\OAuthClientRepository;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class OAuthClientRepositoryTest extends DatabaseTestCase
{
    private OAuthClientRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(OAuthClient::class);
    }

    public function testLookupByClientId(): void
    {
        $client = $this->client('repo-client', '2026-11-01');

        self::assertSame($client, $this->repo->findOneByClientId('repo-client'));
        self::assertNull($this->repo->findOneByClientId('REPO-CLIENT-unknown'));
    }

    public function testDeletesOnlyOldRegistrationsThatNeverObtainedAToken(): void
    {
        $abandoned = $this->client('abandoned', '2026-10-01');
        $recent    = $this->client('recent', '2026-11-01');                       // registered at the cut-off
        $used      = $this->client('used', '2026-10-01');
        $used->markUsed(new DateTimeImmutable('2026-10-02'));
        $connected = $this->client('connected', '2026-10-01');                    // has a grant
        $this->factory->save(new OAuthGrant($this->factory->user(), $connected, ApiToken::SCOPE_READ, bin2hex(random_bytes(16)), new DateTimeImmutable('2027-01-01'), new DateTimeImmutable('2026-10-01')));
        $this->em->flush();

        self::assertSame(1, $this->repo->deleteUnusedRegisteredBefore(new DateTimeImmutable('2026-11-01')));

        $this->em->clear();
        self::assertNull($this->repo->findOneByClientId($abandoned->getClientId()));
        foreach ([$recent, $used, $connected] as $kept) {
            self::assertNotNull($this->repo->findOneByClientId($kept->getClientId()), $kept->getClientId());
        }
    }

    private function client(string $clientId, string $createdAt): OAuthClient
    {
        return $this->factory->save(new OAuthClient(
            clientId: $clientId,
            name: $clientId,
            redirectUris: ['https://client.example.test/callback'],
            createdAt: new DateTimeImmutable($createdAt),
        ));
    }
}
