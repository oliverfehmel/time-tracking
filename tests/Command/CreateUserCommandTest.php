<?php

namespace App\Tests\Command;

use App\Entity\User;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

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

    public function testPasswordIsStoredAsAHashTheUserCanLogInWith(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));
        $tester->execute(['email' => 'hashed@example.test', 'password' => 'a-secure-password']);

        $tester->assertCommandIsSuccessful();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'hashed@example.test']);
        self::assertNotSame('a-secure-password', $user->getPassword());
        self::assertTrue($this->service(UserPasswordHasherInterface::class)->isPasswordValid($user, 'a-secure-password'));
        self::assertStringContainsString('User "hashed@example.test" created with role ROLE_USER', $tester->getDisplay());
    }

    /**
     * The e-mail is stored as entered; the uniqueness check (UniqueEntity) finds the other case only because the
     * column's collation is case-insensitive (MariaDB/MySQL default, as in CI and Docker). With a binary collation
     * or PostgreSQL this test fails — lowercasing e-mails in the app would make it independent of the database.
     */
    public function testEmailInUseWithOtherCaseIsRejected(): void
    {
        $this->factory->user(email: 'case@example.test');
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));

        $tester->execute(['email' => 'Case@Example.test', 'password' => 'a-secure-password']);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        $taken = $this->service(TranslatorInterface::class)->trans('user.email_taken', [], 'validators');
        self::assertNotSame('user.email_taken', $taken);
        self::assertStringContainsString('email: ' . $taken, $tester->getDisplay());
        self::assertSame(1, $this->em->getRepository(User::class)->count(['email' => 'case@example.test']));
    }

    /**
     * @return iterable<string, array{array<string,string>, string}>
     */
    public static function missingArgumentsProvider(): iterable
    {
        yield 'no arguments' => [[], 'Not enough arguments (missing: "email, password")'];
        yield 'no password'  => [['email' => 'no.password@example.test'], 'Not enough arguments (missing: "password")'];
    }

    /**
     * @param array<string,string> $arguments
     */
    #[DataProvider('missingArgumentsProvider')]
    public function testEmailAndPasswordAreRequired(array $arguments, string $message): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage($message);

        $tester->execute($arguments);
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

    public function testRejectsInvalidInputWithoutDatabaseError(): void
    {
        $this->factory->user(email: 'taken@example.test');
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));

        $tester->execute(['email' => 'taken@example.test', 'password' => 'a-secure-password']);
        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('email', $tester->getDisplay());

        $tester->execute(['email' => 'long.name@example.test', 'password' => 'a-secure-password', '--name' => str_repeat('x', 121)]);
        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertStringContainsString('name', $tester->getDisplay());
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'long.name@example.test']));
    }

    public function testRejectsInvalidEmailRoleAndPassword(): void
    {
        $tester    = new CommandTester(new Application(self::$kernel)->find('app:create-user'));
        $longEmail = str_repeat('a', 170) . '@example.test';
        $cases     = [
            ['email', ['email' => 'not-an-email', 'password' => 'a-secure-password']],
            ['email', ['email' => $longEmail, 'password' => 'a-secure-password']],
            ['role', ['email' => 'typo.role@example.test', 'password' => 'a-secure-password', 'role' => 'ROLE_ADMN']],
            ['password', ['email' => 'short.pw@example.test', 'password' => 'short']],
            // Over the hasher's limit: reported, not thrown by hashPassword()
            ['password', ['email' => 'long.pw@example.test', 'password' => str_repeat('x', 5000)]],
            // 2000 characters, but 6000 bytes
            ['password', ['email' => 'multibyte.pw@example.test', 'password' => str_repeat('€', 2000)]],
        ];

        foreach ($cases as [$field, $arguments]) {
            $tester->execute($arguments);
            self::assertSame(Command::INVALID, $tester->getStatusCode(), $arguments['email']);
            self::assertStringContainsString($field, $tester->getDisplay(), $arguments['email']);
        }

        $emails = array_map(static fn(array $case) => $case[1]['email'], $cases);
        self::assertSame([], $this->em->getRepository(User::class)->findBy(['email' => $emails]));
    }

    public function testInvalidUtf8PasswordIsReportedOnce(): void
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:create-user'));

        $tester->execute(['email' => 'latin1.cli@example.test', 'password' => "pass\xE9word-1234"]);

        self::assertSame(Command::INVALID, $tester->getStatusCode());
        self::assertSame(1, substr_count($tester->getDisplay(), 'password:'));
    }
}
