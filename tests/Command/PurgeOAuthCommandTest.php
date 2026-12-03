<?php

namespace App\Tests\Command;

use App\Entity\ApiToken;
use App\Entity\OAuthAccessToken;
use App\Entity\OAuthAuthorizationCode;
use App\Entity\OAuthClient;
use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class PurgeOAuthCommandTest extends DatabaseTestCase
{
    public function testPurgeReportsWhatWasDeleted(): void
    {
        self::mockTime('2026-11-05 10:00:00');
        $abandoned = new OAuthClient(clientId: 'abandoned', name: 'Abandoned', redirectUris: ['https://example.org/cb'], createdAt: new \DateTimeImmutable('2026-10-01'));
        $this->em->persist($abandoned);
        $this->em->flush();

        $tester = new CommandTester(new Application(self::$kernel)->find('app:oauth:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        // SymfonyStyle wraps at the terminal width, which differs between machines and CI
        self::assertStringContainsString('1 client registrations', (string) preg_replace('/\s+/', ' ', $tester->getDisplay()));
        $this->em->clear();
        self::assertNull($this->em->getRepository(OAuthClient::class)->findOneBy(['clientId' => 'abandoned']));
        self::assertSame(Command::SUCCESS, $tester->getStatusCode());
    }

    public function testPurgeDeletesOnlyWhatIsExpiredOrAbandoned(): void
    {
        self::mockTime('2026-11-05 10:00:00');
        $user = $this->factory->user();

        $usedClient   = $this->client('used', '2026-09-01', lastUsed: '2026-10-01');
        $recentClient = $this->client('recent', '2026-11-01');
        $oldClient    = $this->client('old-unused', '2026-10-28');
        // The cut-off for unused registrations is exactly 7 days ago: 2026-10-29 10:00:00 is kept, a second before is not
        $cutOffClient = $this->client('at-cut-off', '2026-10-29 10:00:00');
        $beforeCutOff = $this->client('before-cut-off', '2026-10-29 09:59:59');

        $active  = $this->grant($usedClient, $user, expiresAt: '2027-01-01');
        // Never marked as used but with a live connection: kept, or the cascade would disconnect the user
        $connectedClient = $this->client('connected-unused', '2026-09-01');
        $connected       = $this->grant($connectedClient, $user, expiresAt: '2027-01-01');
        $expired = $this->grant($this->client('expired-grant', '2026-06-01', lastUsed: '2026-06-01'), $user, expiresAt: '2026-11-05 10:00:00');

        $validToken   = $this->accessToken($active, '2026-11-05 10:30:00');
        $expiredToken = $this->accessToken($active, '2026-11-05 09:59:59');
        $expiringNow  = $this->accessToken($active, '2026-11-05 10:00:00');
        $this->accessToken($expired, '2026-11-05 11:00:00');

        // Codes are kept for a day after they expire (a replayed code can still revoke its connection)
        $recentCode = $this->code($usedClient, $user, '2026-11-04 10:00:01');
        $oldCode    = $this->code($usedClient, $user, '2026-11-04 10:00:00');

        $tester = new CommandTester(new Application(self::$kernel)->find('app:oauth:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString(
            'Deleted 1 authorization codes, 2 access tokens, 1 connections and 2 client registrations.',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );

        $this->em->clear();
        self::assertNotNull($this->em->find(OAuthClient::class, $usedClient->getId()));
        self::assertNotNull($this->em->find(OAuthClient::class, $recentClient->getId()), 'registered less than 7 days ago');
        self::assertNull($this->em->find(OAuthClient::class, $oldClient->getId()));
        self::assertNotNull($this->em->find(OAuthClient::class, $cutOffClient->getId()), 'registered exactly at the cut-off');
        self::assertNull($this->em->find(OAuthClient::class, $beforeCutOff->getId()));
        self::assertNotNull($this->em->find(OAuthGrant::class, $active->getId()));
        self::assertNotNull($this->em->find(OAuthClient::class, $connectedClient->getId()), 'a client with a live connection');
        self::assertNotNull($this->em->find(OAuthGrant::class, $connected->getId()));
        self::assertNull($this->em->find(OAuthGrant::class, $expired->getId()));
        self::assertNotNull($this->em->find(OAuthAccessToken::class, $validToken->getId()));
        self::assertNull($this->em->find(OAuthAccessToken::class, $expiredToken->getId()));
        self::assertNull($this->em->find(OAuthAccessToken::class, $expiringNow->getId()), 'expires exactly now');
        self::assertSame(1, $this->em->getRepository(OAuthAccessToken::class)->count([]), 'tokens of the expired connection are gone with it');
        self::assertNotNull($this->em->find(OAuthAuthorizationCode::class, $recentCode->getId()));
        self::assertNull($this->em->find(OAuthAuthorizationCode::class, $oldCode->getId()));
    }

    public function testNothingToPurge(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:oauth:purge'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString(
            'Deleted 0 authorization codes, 0 access tokens, 0 connections and 0 client registrations.',
            (string) preg_replace('/\s+/', ' ', $tester->getDisplay()),
        );
    }

    private function client(string $clientId, string $createdAt, ?string $lastUsed = null): OAuthClient
    {
        $client = new OAuthClient(clientId: $clientId, name: $clientId, redirectUris: ['https://example.org/cb'], createdAt: new DateTimeImmutable($createdAt));
        if ($lastUsed !== null) {
            $client->markUsed(new DateTimeImmutable($lastUsed));
        }

        return $this->factory->save($client);
    }

    private function grant(OAuthClient $client, User $user, string $expiresAt): OAuthGrant
    {
        return $this->factory->save(new OAuthGrant(
            user: $user,
            client: $client,
            scope: ApiToken::SCOPE_READ_WRITE,
            refreshTokenFamily: bin2hex(random_bytes(16)),
            refreshTokenExpiresAt: new DateTimeImmutable($expiresAt),
            createdAt: new DateTimeImmutable('2026-06-01'),
        ));
    }

    private function accessToken(OAuthGrant $grant, string $expiresAt): OAuthAccessToken
    {
        return $this->factory->save(new OAuthAccessToken($grant, bin2hex(random_bytes(32)), new DateTimeImmutable($expiresAt)));
    }

    private function code(OAuthClient $client, User $user, string $expiresAt): OAuthAuthorizationCode
    {
        return $this->factory->save(new OAuthAuthorizationCode(
            client: $client,
            user: $user,
            codeHash: bin2hex(random_bytes(32)),
            redirectUri: 'https://example.org/cb',
            codeChallenge: str_repeat('c', 43),
            scope: ApiToken::SCOPE_READ,
            expiresAt: new DateTimeImmutable($expiresAt),
        ));
    }
}
