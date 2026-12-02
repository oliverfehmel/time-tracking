<?php

namespace App\Tests\Command;

use App\Entity\User;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

final class CreateUserCommandTest extends DatabaseTestCase
{
    public function testCreatesUserWithNameAndRole(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));
        $tester->execute([
            'email'    => 'cli.admin@example.test',
            'password' => 'a-secure-password',
            'role'     => 'ROLE_ADMIN',
            '--name'   => ' CLI Admin ',
        ]);

        $tester->assertCommandIsSuccessful();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'cli.admin@example.test']);
        self::assertSame('CLI Admin', $user->getName());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
    }

    public function testNameIsOptional(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));
        $tester->execute(['email' => 'cli.user@example.test', 'password' => 'a-secure-password']);

        $tester->assertCommandIsSuccessful();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'cli.user@example.test']);
        self::assertSame('', $user->getName());
        self::assertSame(['ROLE_USER'], $user->getRoles());
    }
}
