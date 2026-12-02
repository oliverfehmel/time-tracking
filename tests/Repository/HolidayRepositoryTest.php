<?php

namespace App\Tests\Repository;

use App\Entity\Holiday;
use App\Repository\HolidayRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * Holidays are personal: only the assigned users' holidays count. Dates are calendar days (see
 * {@see AbsenceRequestRepositoryTest} for why the tests run ahead of UTC).
 */
final class HolidayRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private HolidayRepository $repo;

    protected function setUp(): void
    {
        self::useAppTimeZone('Pacific/Auckland');
        parent::setUp();
        $this->repo = $this->em->getRepository(Holiday::class);
    }

    public function testHolidaysOfAUserIncludeBothEndsOfTheRange(): void
    {
        $user   = $this->factory->user();
        $other  = $this->factory->user();
        $last   = $this->factory->holiday('2026-11-30', [$user]);
        $first  = $this->factory->holiday('2026-11-01', [$user, $other]);
        $this->factory->holiday('2026-10-31', [$user]);
        $this->factory->holiday('2026-12-01', [$user]);
        $this->factory->holiday('2026-11-15', [$other]);
        $this->factory->holiday('2026-11-16');

        $found = $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'));

        self::assertSame([$first, $last], $found, 'sorted by date');
    }

    public function testSingleDayRange(): void
    {
        $user    = $this->factory->user();
        $holiday = $this->factory->holiday('2026-11-05', [$user], halfDay: true);

        self::assertSame([$holiday], $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-05')));
        self::assertSame([], $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-06'), new DateTimeImmutable('2026-11-06')));
    }

    public function testHolidaysOfSeveralUsersTakeAnExclusiveEndAndAreReturnedOnce(): void
    {
        $a      = $this->factory->user();
        $b      = $this->factory->user();
        $c      = $this->factory->user();
        $shared = $this->factory->holiday('2026-11-01', [$a, $b]);
        $own    = $this->factory->holiday('2026-11-30', [$b]);
        $this->factory->holiday('2026-12-01', [$a]);
        $this->factory->holiday('2026-10-31', [$b]);
        $this->factory->holiday('2026-11-10', [$c]);

        $found = $this->repo->findForUsersInMonth([$a->getId(), $b->getId()], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01'));

        self::assertSame([$shared, $own], $found);
        self::assertSame([], $this->repo->findForUsersInMonth([], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01')));
    }
}
