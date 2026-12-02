<?php

namespace App\Tests\Repository;

use App\Entity\AbsenceQuota;
use App\Repository\AbsenceQuotaRepository;
use App\Tests\Support\DatabaseTestCase;

final class AbsenceQuotaRepositoryTest extends DatabaseTestCase
{
    private AbsenceQuotaRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->em->getRepository(AbsenceQuota::class);
    }

    public function testQuotaIsPerUserTypeAndYear(): void
    {
        $user     = $this->factory->user();
        $vacation = $this->factory->absenceType();
        $sick     = $this->factory->absenceType();
        $this->factory->quota($this->factory->user(), $vacation, 2026, 25.0); // saved first, so a lookup without the user finds it
        $quota    = $this->factory->quota($user, $vacation, 2026, 30.0);
        $this->factory->quota($user, $vacation, 2027, 28.0);

        self::assertSame($quota, $this->repo->findOneFor($user, $vacation, 2026));
        self::assertNull($this->repo->findOneFor($user, $sick, 2026));
        self::assertNull($this->repo->findOneFor($user, $vacation, 2025));
    }

    public function testQuotasOfAUserInAYear(): void
    {
        $user      = $this->factory->user();
        $vacation  = $this->factory->quota($user, $this->factory->absenceType(), 2026, 30.0);
        $unlimited = $this->factory->quota($user, $this->factory->absenceType(), 2026, null);
        $this->factory->quota($user, $this->factory->absenceType(), 2025, 30.0);
        $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2026, 30.0);

        self::assertEqualsCanonicalizing([$vacation->getId(), $unlimited->getId()], array_map(static fn(AbsenceQuota $q) => $q->getId(), $this->repo->findForUserYear($user, 2026)));
        self::assertEqualsCanonicalizing([$vacation->getId(), $unlimited->getId()], array_map(static fn(AbsenceQuota $q) => $q->getId(), $this->repo->findForUserInYear($user, 2026)));
    }
}
