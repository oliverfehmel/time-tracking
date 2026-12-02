<?php

namespace App\Tests\Repository;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\Security\Core\Exception\UnsupportedUserException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;

final class UserRepositoryTest extends DatabaseTestCase
{
    private UserRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(User::class);
    }

    public function testAdminEmailsAreTheSortedAddressesOfAdminsOnly(): void
    {
        $this->factory->admin('zoe.admin@repo.test');
        $this->factory->user('user@repo.test');
        $this->factory->admin('anna.admin@repo.test');

        $emails = array_values(array_filter($this->repo->findAdminEmails(), static fn(string $e) => str_ends_with($e, '@repo.test')));

        self::assertSame(['anna.admin@repo.test', 'zoe.admin@repo.test'], $emails);
    }

    public function testUsersAreOrderedByName(): void
    {
        $this->factory->user(name: 'Repo Zimmermann');
        $this->factory->user(name: 'Repo Adler');
        $this->factory->user(name: 'Repo Meier');

        $names = array_values(array_filter(
            array_map(static fn(User $u) => $u->getName(), $this->repo->findAllOrderedByName()),
            static fn(string $name) => str_starts_with($name, 'Repo '),
        ));

        self::assertSame(['Repo Adler', 'Repo Meier', 'Repo Zimmermann'], $names);
    }

    public function testUpgradedPasswordHashIsStored(): void
    {
        $user = $this->factory->user();

        $this->repo->upgradePassword($user, 'new-hash');
        $this->em->clear();

        self::assertSame('new-hash', $this->em->find(User::class, $user->getId())->getPassword());
    }

    public function testUpgradeRejectsOtherUserClasses(): void
    {
        $this->expectException(UnsupportedUserException::class);

        $this->repo->upgradePassword($this->createStub(PasswordAuthenticatedUserInterface::class), 'new-hash');
    }
}
