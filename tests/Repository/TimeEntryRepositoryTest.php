<?php

namespace App\Tests\Repository;

use App\Entity\TimeEntry;
use App\Repository\TimeEntryRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * Range, overlap and running-entry queries. Runs in a zone far from UTC (UTC+13 in November), so a local day starts
 * on the previous UTC day — the stored UTC values must still be compared as points in time.
 */
final class TimeEntryRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private TimeEntryRepository $repo;

    protected function setUp(): void
    {
        self::useAppTimeZone('Pacific/Auckland');
        parent::setUp();
        $this->repo = $this->em->getRepository(TimeEntry::class);
    }

    public function testRunningEntryIsTheOpenOneOfTheUser(): void
    {
        $user  = $this->factory->user();
        $other = $this->factory->user();
        $this->factory->timeEntry($user, '2026-11-05 08:00', '2026-11-05 12:00');
        $this->factory->timeEntry($other, '2026-11-05 09:00', null);

        self::assertNull($this->repo->findRunningForUser($user));

        $running = $this->factory->timeEntry($user, '2026-11-05 13:00', null);
        self::assertSame($running, $this->repo->findRunningForUser($user));
    }

    public function testOfSeveralOpenEntriesTheLatestCounts(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2026-11-04 08:00', null);
        $latest = $this->factory->timeEntry($user, '2026-11-05 08:00', null);

        self::assertSame($latest, $this->repo->findRunningForUser($user));
    }

    public function testEntriesBetweenTouchTheRangeButNotItsBoundaries(): void
    {
        $user = $this->factory->user();
        $late      = $this->factory->timeEntry($user, '2026-11-05 23:30', '2026-11-06 00:30');
        $this->factory->timeEntry($user, '2026-11-04 22:00', '2026-11-05 00:00'); // ends at the start
        $inside    = $this->factory->timeEntry($user, '2026-11-05 08:00', '2026-11-05 12:00');
        $this->factory->timeEntry($user, '2026-11-06 00:00', '2026-11-06 02:00'); // starts at the end
        $overnight = $this->factory->timeEntry($user, '2026-11-04 23:00', '2026-11-05 01:00');
        $this->factory->timeEntry($this->factory->user(), '2026-11-05 09:00', '2026-11-05 10:00');

        $found = $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-06'));

        self::assertSame([$overnight, $inside, $late], $found, 'sorted by start');
    }

    public function testIntervalsBetweenAreTheEntriesBetweenAsLocalTimes(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2026-11-04 22:00', '2026-11-05 00:00'); // ends at the start
        $this->factory->timeEntry($user, '2026-11-04 23:00', '2026-11-05 01:00');
        $this->factory->timeEntry($user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($user, '2026-11-06 00:00', '2026-11-06 02:00'); // starts at the end
        $this->factory->timeEntry($this->factory->user(), '2026-11-05 09:00', '2026-11-05 10:00');
        $from = new DateTimeImmutable('2026-11-05');
        $to   = new DateTimeImmutable('2026-11-06');

        $intervals = $this->repo->findIntervalsForUserBetween($user, $from, $to);

        self::assertSame(
            [['2026-11-04 23:00 Pacific/Auckland', '2026-11-05 01:00 Pacific/Auckland'], ['2026-11-05 08:00 Pacific/Auckland', null]],
            array_map(static fn(array $i) => [$i['startedAt']->format('Y-m-d H:i e'), $i['stoppedAt']?->format('Y-m-d H:i e')], $intervals),
            'sorted by start, in the current zone',
        );
        self::assertSame(
            array_map(static fn(TimeEntry $e) => $e->getStartedAt()->getTimestamp(), $this->repo->findForUserBetween($user, $from, $to)),
            array_map(static fn(array $i) => $i['startedAt']->getTimestamp(), $intervals),
        );
    }

    public function testRunningEntryStartedBeforeTheRangeIsIncluded(): void
    {
        $user    = $this->factory->user();
        $running = $this->factory->timeEntry($user, '2026-11-03 08:00', null);
        $this->factory->timeEntry($user, '2026-11-06 08:00', null); // starts after the range

        $found = $this->repo->findForUserBetween($user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-06'));

        self::assertSame([$running], $found);
    }

    public function testOverlapsLeaveOutTheEntryBeingEdited(): void
    {
        $user    = $this->factory->user();
        $running = $this->factory->timeEntry($user, '2026-11-05 11:30', null);
        $this->factory->timeEntry($user, '2026-11-05 12:00', '2026-11-05 13:00'); // starts at the end
        $other   = $this->factory->timeEntry($user, '2026-11-05 09:30', '2026-11-05 11:00');
        $this->factory->timeEntry($user, '2026-11-05 07:00', '2026-11-05 08:00'); // ends at the start
        $edited  = $this->factory->timeEntry($user, '2026-11-05 08:00', '2026-11-05 10:00');
        $this->factory->timeEntry($this->factory->user(), '2026-11-05 10:00', '2026-11-05 11:00'); // another user

        $from = new DateTimeImmutable('2026-11-05 08:00');
        $to   = new DateTimeImmutable('2026-11-05 12:00');

        self::assertSame([$edited, $other, $running], $this->repo->findOverlappingForUser($user, $from, $to), 'sorted by start');
        self::assertSame([$other, $running], $this->repo->findOverlappingForUser($user, $from, $to, $edited));
        self::assertSame([$edited, $other, $running], $this->repo->findOverlappingForUser($user, $from, $to, new TimeEntry()), 'an unsaved entry excludes nothing');
    }
}
