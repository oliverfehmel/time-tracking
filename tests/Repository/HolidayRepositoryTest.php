<?php

namespace App\Tests\Repository;

use App\Entity\Holiday;
use App\Repository\HolidayRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Holidays are personal: only the assigned users' holidays count. Dates are calendar days, so the tests run ahead of
 * and behind UTC (see {@see AppTimeZone::zonesAroundUtc()}).
 */
final class HolidayRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private HolidayRepository $repo;

    protected function setUp(): void
    {
        // the kernel boots in start(), once the test's time zone is set
    }

    private function start(string $zone): void
    {
        self::useAppTimeZone($zone);
        parent::setUp();
        $this->repo = $this->em->getRepository(Holiday::class);
    }

    #[DataProvider('zonesAroundUtc')]
    public function testHolidaysOfAUserIncludeBothEndsOfTheRange(string $zone): void
    {
        $this->start($zone);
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

    #[DataProvider('zonesAroundUtc')]
    public function testSingleDayRange(string $zone): void
    {
        $this->start($zone);
        $user    = $this->factory->user();
        $holiday = $this->factory->holiday('2026-11-05', [$user], halfDay: true);

        self::assertSame([$holiday], $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-05')));
        self::assertSame([], $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-06'), new DateTimeImmutable('2026-11-06')));
    }

    #[DataProvider('zonesAroundUtc')]
    public function testHolidaysOfSeveralUsersTakeAnExclusiveEndAndAreReturnedOnce(string $zone): void
    {
        $this->start($zone);
        $a      = $this->factory->user();
        $b      = $this->factory->user();
        $c      = $this->factory->user();
        $own    = $this->factory->holiday('2026-11-30', [$b]);
        $this->factory->holiday('2026-12-01', [$a]);
        $middle = $this->factory->holiday('2026-11-12', [$a]);
        $shared = $this->factory->holiday('2026-11-01', [$a, $b]);
        $this->factory->holiday('2026-10-31', [$b]);
        $this->factory->holiday('2026-11-10', [$c]);

        $found = $this->repo->findForUsersInMonth([$a->getId(), $b->getId()], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01'));

        self::assertSame([$shared, $middle, $own], $found, 'sorted by date');
        self::assertSame([], $this->repo->findForUsersInMonth([], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01')));
    }
}
