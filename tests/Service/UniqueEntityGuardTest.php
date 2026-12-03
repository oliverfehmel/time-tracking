<?php

namespace App\Tests\Service;

use App\Entity\AbsenceType;
use App\Entity\User;
use App\Service\DomainRuleViolation;
use App\Service\UniqueEntityGuard;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UniqueEntityGuardTest extends DatabaseTestCase
{
    public function testADuplicateIsAConflictWithTheFormMessage(): void
    {
        $this->factory->user('taken@example.test');
        $user = new User();
        $user->setEmail('taken@example.test');

        $violation = $this->violationOf($user);

        self::assertSame('duplicate', $violation->rule);
        self::assertSame(409, $violation->status);
        self::assertSame('email', $violation->propertyPath);
        self::assertSame('This email address is already in use.', $violation->trans($this->service(TranslatorInterface::class), 'en'));
    }

    public function testTheReportedFieldCanBeRenamedForTheInput(): void
    {
        $this->factory->absenceType('vacation');
        $type = new AbsenceType();
        $type->setName('Another name');
        $type->setKeyName('vacation');

        self::assertSame('key', $this->violationOf($type, ['keyName' => 'key'])->propertyPath);
    }

    public function testARejectedChangeOfAManagedEntityIsReloaded(): void
    {
        $this->factory->user('taken@example.test');
        $user = $this->factory->user('mine@example.test');
        $user->setEmail('taken@example.test');

        $this->violationOf($user);

        // A later flush in the same request must not store the rejected value
        self::assertSame('mine@example.test', $user->getEmail());
        $this->em->flush();
        $this->em->clear();
        self::assertSame('mine@example.test', $this->em->find(User::class, $user->getId())->getEmail());
    }

    public function testUniqueValuesPass(): void
    {
        $user = $this->factory->user('mine@example.test');
        $user->setName('Renamed');

        $this->service(UniqueEntityGuard::class)->assertUnique($user);

        self::assertSame('Renamed', $user->getName());
    }

    /**
     * @param array<string,string> $paths
     */
    private function violationOf(object $entity, array $paths = []): DomainRuleViolation
    {
        try {
            $this->service(UniqueEntityGuard::class)->assertUnique($entity, $paths);
        } catch (DomainRuleViolation $violation) {
            return $violation;
        }

        self::fail('No violation');
    }
}
