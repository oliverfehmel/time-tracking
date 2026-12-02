<?php

namespace App\Tests\Repository;

use App\Entity\AbsenceType;
use App\Repository\AbsenceTypeRepository;
use App\Tests\Support\DatabaseTestCase;

final class AbsenceTypeRepositoryTest extends DatabaseTestCase
{
    public function testOnlyActiveTypesSortedByName(): void
    {
        /** @var AbsenceTypeRepository $repo */
        $repo = $this->em->getRepository(AbsenceType::class);
        $this->em->createQuery('UPDATE ' . AbsenceType::class . ' t SET t.isActive = false')->execute();

        $vacation = $this->factory->absenceType(name: 'Vacation');
        $sick     = $this->factory->absenceType(name: 'Sick leave');
        $this->factory->absenceType(active: false, name: 'Archived');

        self::assertSame([$sick, $vacation], $repo->findActive());
        self::assertSame([$sick, $vacation], $repo->findActiveOrdered());
    }
}
