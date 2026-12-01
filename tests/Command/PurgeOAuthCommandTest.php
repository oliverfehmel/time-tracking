<?php

namespace App\Tests\Command;

use App\Entity\OAuthClient;
use App\Tests\Support\DatabaseTestCase;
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
}
