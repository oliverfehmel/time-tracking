<?php

namespace App\Tests\Entity;

use App\Entity\TimeEntry;
use App\Entity\User;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testEveryUserHasRoleUserExactlyOnce(): void
    {
        $user = new User();
        self::assertSame(['ROLE_USER'], $user->getRoles());

        $user->setRoles(['ROLE_ADMIN']);
        self::assertEqualsCanonicalizing(['ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());

        $user->setRoles(['ROLE_USER', 'ROLE_ADMIN']);
        self::assertCount(2, $user->getRoles());
    }

    public function testSessionDataDoesNotContainThePasswordHash(): void
    {
        $user = new User();
        $user->setEmail('anna@example.test');
        $user->setPassword('$2y$13$secret-password-hash');

        $serialized = serialize($user);

        self::assertStringNotContainsString('secret-password-hash', $serialized);
        // A changed password changes the session data, so other sessions are logged out
        $other = clone $user;
        $other->setPassword('$2y$13$another-hash');
        self::assertNotSame($serialized, serialize($other));
    }

    public function testTimeEntriesKnowTheirOwner(): void
    {
        $user  = new User();
        $entry = new TimeEntry();

        $user->addTimeEntry($entry);
        $user->addTimeEntry($entry);

        self::assertSame($user, $entry->getUser());
        self::assertCount(1, $user->getTimeEntries());

        $user->removeTimeEntry($entry);
        self::assertNull($entry->getUser());
        self::assertCount(0, $user->getTimeEntries());
    }
}
