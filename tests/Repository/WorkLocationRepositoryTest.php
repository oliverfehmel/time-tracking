<?php

namespace App\Tests\Repository;

use App\Entity\WorkLocation;
use App\Entity\WorkLocationType;
use App\Repository\WorkLocationRepository;
use App\Repository\WorkLocationTypeRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Work locations are one record per user and calendar day; the day queries run ahead of and behind UTC (see
 * {@see AppTimeZone::zonesAroundUtc()}).
 */
final class WorkLocationRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private WorkLocationRepository $repo;

    protected function setUp(): void
    {
        // the kernel boots in start(), once the test's time zone is set
    }

    private function start(string $zone): void
    {
        self::useAppTimeZone($zone);
        parent::setUp();
        $this->repo = $this->em->getRepository(WorkLocation::class);
    }

    #[DataProvider('zonesAroundUtc')]
    public function testTypeMapCoversTheRangeWithAnExclusiveEnd(string $zone): void
    {
        $this->start($zone);
        $user   = $this->factory->user();
        $office = $this->factory->workLocationType();
        $home   = $this->factory->workLocationType();
        $this->factory->workLocation($user, '2025-12-31', $office);
        $this->factory->workLocation($user, '2026-01-01', $home);
        $this->factory->workLocation($user, '2026-07-15', $office);
        $this->factory->workLocation($user, '2026-12-31', $home);
        $this->factory->workLocation($user, '2027-01-01', $office);
        $this->factory->workLocation($this->factory->user(), '2026-03-02', $office);

        $map = $this->repo->buildTypeMapForUser($user, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01'));

        ksort($map);
        self::assertSame(['2026-01-01' => $home, '2026-07-15' => $office, '2026-12-31' => $home], $map);
        self::assertSame([], $this->repo->buildTypeMapForUser($this->factory->user(), new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2027-01-01')));
    }

    #[DataProvider('zonesAroundUtc')]
    public function testRecordOfADayIgnoresTheTimeOfDay(string $zone): void
    {
        $this->start($zone);
        $user     = $this->factory->user();
        $location = $this->factory->workLocation($user, '2026-11-05', $this->factory->workLocationType());
        $this->factory->workLocation($this->factory->user(), '2026-11-06', $this->factory->workLocationType());

        self::assertSame($location, $this->repo->findForUserOnDate($user, new DateTimeImmutable('2026-11-05 23:30')));
        self::assertSame($location, $this->repo->findForUserOnDate($user, new DateTimeImmutable('2026-11-05 00:00')));
        self::assertNull($this->repo->findForUserOnDate($user, new DateTimeImmutable('2026-11-06 08:00')));
    }

    public function testActiveTypesByNameAndTheDefault(): void
    {
        $this->start('UTC');
        /** @var WorkLocationTypeRepository $types */
        $types = $this->em->getRepository(WorkLocationType::class);
        foreach ($types->findAll() as $existing) {
            $this->em->remove($existing);
        }
        $this->em->flush();

        $home   = $this->factory->workLocationType(active: true);
        $home->setName('Home office');
        $office = $this->factory->workLocationType(default: true);
        $office->setName('Büro');
        $this->factory->workLocationType(active: false)->setName('Archived');
        $this->em->flush();

        self::assertSame([$office, $home], $types->findActive());
        self::assertSame($office, $types->findDefault());
    }
}
