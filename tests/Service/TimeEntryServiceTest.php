<?php

namespace App\Tests\Service;

use App\Entity\TimeEntry;
use App\Entity\User;
use App\Service\DomainRuleViolation;
use App\Service\TimeEntryService;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

final class TimeEntryServiceTest extends DatabaseTestCase
{
    private TimeEntryService $service;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
        // The settings row always exists in a running app; getOrCreate() would otherwise flush mid-test.
        $this->factory->settings();
        $this->service = $this->service(TimeEntryService::class);
        $this->user    = $this->factory->user();
    }

    public function testStartUsesClockAndStopFinishesEntry(): void
    {
        $entry = $this->service->start($this->user);
        self::assertSame('2026-11-05 10:00:00', $entry->getStartedAt()->format('Y-m-d H:i:s'));
        self::assertTrue($entry->isRunning());

        self::mockTime('2026-11-05 12:30:00');
        [$stopped] = $this->service->stop($this->user);

        self::assertSame($entry->getId(), $stopped->getId());
        self::assertSame('2026-11-05 12:30:00', $stopped->getStoppedAt()->format('Y-m-d H:i:s'));
    }

    public function testStartWhileRunningIsAConflict(): void
    {
        $this->service->start($this->user);

        $violation = $this->catchViolation(fn() => $this->service->start($this->user));

        self::assertSame('timer_already_running', $violation->rule);
        self::assertSame(409, $violation->status);
    }

    public function testStopWithoutTimerIsAConflict(): void
    {
        $violation = $this->catchViolation(fn() => $this->service->stop($this->user));

        self::assertSame('no_running_timer', $violation->rule);
        self::assertSame(409, $violation->status);
    }

    public function testStopAtAnEarlierTime(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        self::mockTime('2026-11-05 19:00:00');

        [$stopped] = $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 17:15'));

        self::assertSame('2026-11-05 17:15:00', $stopped->getStoppedAt()->format('Y-m-d H:i:s'));
        $this->em->refresh($stopped);
        self::assertFalse($stopped->isRunning());
    }

    public function testStopOnTheStartDayForATimerForgottenOvernight(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-04 08:00', null);

        [$stopped] = $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-04 16:30'));

        self::assertSame('2026-11-04 16:30:00', $stopped->getStoppedAt()->format('Y-m-d H:i:s'));
    }

    public function testStopAtAnInvalidTimeKeepsTheTimerRunning(): void
    {
        $entry = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);

        $before = $this->catchViolation(fn() => $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 07:59')));
        self::assertSame('timer_stop_before_start', $before->rule);

        $future = $this->catchViolation(fn() => $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 10:01')));
        self::assertSame('time_in_future', $future->rule);

        $this->em->refresh($entry);
        self::assertTrue($entry->isRunning());
    }

    public function testStopAtAnEarlierTimeRespectsTheEditLocksBeforeChangingAnything(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $entry = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);

        $violation = $this->catchViolation(fn() => $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 09:00')));
        self::assertSame('time_editing_disabled', $violation->rule);
        self::assertTrue($entry->isRunning(), 'the entity is not touched before the lock check');

        // Admins (API/MCP) bypass the locks
        [$stopped] = $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 09:00'), enforceLocks: false);
        self::assertSame('2026-11-05 09:00:00', $stopped->getStoppedAt()->format('Y-m-d H:i:s'));
    }

    public function testStopEarlierChecksTheMonthOfTheStart(): void
    {
        self::mockTime('2026-12-01 10:00:00');
        $entry = $this->factory->timeEntry($this->user, '2026-10-31 22:00', null);

        self::assertSame('month_not_editable', $this->catchViolation(fn() => $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-01 06:00')))->rule);
        self::assertTrue($entry->isRunning());
    }

    public function testStopAtAnEarlierTimeSplitsTheTimerAroundEntriesRecordedMeanwhile(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 09:00', '2026-11-05 09:30');
        $this->factory->timeEntry($this->user, '2026-11-05 09:40', '2026-11-05 09:50');

        $entries = $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 09:58'));

        self::assertSame(
            ['08:00-09:00', '09:30-09:40', '09:50-09:58'],
            array_map(static fn(TimeEntry $e) => $e->getStartedAt()->format('H:i') . '-' . $e->getStoppedAt()->format('H:i'), $entries),
        );
        self::assertSame($timer, $entries[0]);
        self::assertNotNull($entries[2]->getId());
        self::assertCount(5, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $this->user]));
    }

    public function testStopNowSplitsTheTimerAroundEntriesRecordedMeanwhile(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 09:00', '2026-11-05 09:30');

        $entries = $this->service->stop($this->user);

        self::assertSame(
            ['08:00-09:00', '09:30-10:00'],
            array_map(static fn(TimeEntry $e) => $e->getStartedAt()->format('H:i') . '-' . $e->getStoppedAt()->format('H:i'), $entries),
        );
        self::assertSame($timer, $entries[0]);
    }

    public function testStopNowStillStopsWhenOtherEntriesCoverThePeriod(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 09:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', '2026-11-05 10:00');

        [$stopped] = $this->service->stop($this->user);

        self::assertSame($timer, $stopped);
        self::assertSame('2026-11-05 10:00', $stopped->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testStopEarlierRejectsAPeriodCoveredByOtherEntries(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', '2026-11-05 09:00');

        self::assertSame('time_range_fully_overlaps', $this->catchViolation(fn() => $this->service->stopEarlier($this->user, new DateTimeImmutable('2026-11-05 08:30')))->rule);
        self::assertTrue($timer->isRunning());
    }

    public function testStartAtAnEarlierTime(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-05 06:00', '2026-11-05 07:00');

        $entry = $this->service->start($this->user, new DateTimeImmutable('2026-11-05 08:00'));

        self::assertSame('2026-11-05 08:00:00', $entry->getStartedAt()->format('Y-m-d H:i:s'));
        self::assertTrue($entry->isRunning());
    }

    public function testStartAtAnInvalidEarlierTime(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', '2026-11-05 09:00');

        self::assertSame('timer_start_overlaps', $this->catchViolation(fn() => $this->service->start($this->user, new DateTimeImmutable('2026-11-05 08:30')))->rule);
        self::assertSame('time_in_future', $this->catchViolation(fn() => $this->service->start($this->user, new DateTimeImmutable('2026-11-05 10:30')))->rule);
        self::assertSame('month_not_editable', $this->catchViolation(fn() => $this->service->start($this->user, new DateTimeImmutable('2026-09-30 08:00')))->rule);

        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        self::assertSame('time_editing_disabled', $this->catchViolation(fn() => $this->service->start($this->user, new DateTimeImmutable('2026-11-05 09:30')))->rule);
        self::assertTrue($this->service->start($this->user, new DateTimeImmutable('2026-11-05 09:30'), enforceLocks: false)->isRunning());
    }

    public function testCreateWithoutOverlap(): void
    {
        $entry = $this->entry('2026-11-04 08:00', '2026-11-04 12:00');

        self::assertFalse($this->service->create($entry));
        self::assertNotNull($entry->getId());
    }

    public function testOnlyOneRunningEntryPerUser(): void
    {
        // The entry form allows an empty end time: without a running timer that starts one ...
        $open = new TimeEntry();
        $open->setUser($this->user);
        $open->setStartedAt(new DateTimeImmutable('2026-11-05 08:00'));
        $this->service->create($open);
        self::assertTrue($open->isRunning());

        // ... but not a second one next to it
        $second = new TimeEntry();
        $second->setUser($this->user);
        $second->setStartedAt(new DateTimeImmutable('2026-11-05 07:00'));
        $violation = $this->catchViolation(fn() => $this->service->create($second));
        self::assertSame('timer_already_running', $violation->rule);
        self::assertSame(409, $violation->status);

        // Re-opening a finished entry while the timer runs is rejected as well (and reverted)
        $finished = $this->factory->timeEntry($this->user, '2026-11-04 08:00', '2026-11-04 12:00');
        $original = $finished->getStartedAt();
        $reflection = new \ReflectionProperty(TimeEntry::class, 'stoppedAt');
        $reflection->setValue($finished, null);
        $violation = $this->catchViolation(fn() => $this->service->update($finished, $original));
        self::assertSame('timer_already_running', $violation->rule);
        self::assertSame('12:00', $finished->getStoppedAt()?->format('H:i'));

        // Editing the running entry itself stays possible
        $open->setStartedAt(new DateTimeImmutable('2026-11-05 07:30'));
        self::assertFalse($this->service->update($open, new DateTimeImmutable('2026-11-05 08:00')));
        self::assertTrue($open->isRunning());
    }

    public function testCreateCutsAwayPartialOverlap(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-04 08:00', '2026-11-04 10:00');
        $entry = $this->entry('2026-11-04 09:00', '2026-11-04 12:00');

        self::assertTrue($this->service->create($entry));
        self::assertSame('10:00', $entry->getStartedAt()->format('H:i'));
        self::assertSame('12:00', $entry->getStoppedAt()->format('H:i'));
    }

    public function testCreateRejectsFullOverlap(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-04 08:00', '2026-11-04 13:00');

        $violation = $this->catchViolation(fn() => $this->service->create($this->entry('2026-11-04 09:00', '2026-11-04 12:00')));

        self::assertSame('time_range_fully_overlaps', $violation->rule);
        self::assertSame(422, $violation->status);
        self::assertCount(1, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $this->user]));
    }

    public function testRunningTimerCountsAsOccupiedUntilNow(): void
    {
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);

        $violation = $this->catchViolation(fn() => $this->service->create($this->entry('2026-11-05 08:30', '2026-11-05 09:30')));

        self::assertSame('time_range_fully_overlaps', $violation->rule);
    }

    public function testLockedMonthIsEnforcedUnlessDisabled(): void
    {
        $violation = $this->catchViolation(fn() => $this->service->create($this->entry('2026-09-30 08:00', '2026-09-30 12:00')));
        self::assertSame('month_not_editable', $violation->rule);
        self::assertSame(403, $violation->status);

        // Previous month is still editable
        self::assertFalse($this->service->create($this->entry('2026-10-01 08:00', '2026-10-01 12:00')));
        // Admin path via API skips the locks
        self::assertFalse($this->service->create($this->entry('2026-09-30 08:00', '2026-09-30 12:00'), enforceLocks: false));
    }

    public function testEditingSettingIsEnforced(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);

        $violation = $this->catchViolation(fn() => $this->service->create($this->entry('2026-11-04 08:00', '2026-11-04 12:00')));

        self::assertSame('time_editing_disabled', $violation->rule);
        self::assertSame(403, $violation->status);
    }

    public function testUpdateChecksOriginalAndNewMonth(): void
    {
        $entry = $this->factory->timeEntry($this->user, '2026-09-15 08:00', '2026-09-15 12:00');
        $original = $entry->getStartedAt();
        $entry->setStartedAt(new DateTimeImmutable('2026-11-04 08:00'));
        $entry->setStoppedAt(new DateTimeImmutable('2026-11-04 12:00'));

        $violation = $this->catchViolation(fn() => $this->service->update($entry, $original));

        self::assertSame('month_not_editable', $violation->rule);
        // The rejected change was reverted in the unit of work
        self::assertSame('2026-09-15 08:00', $entry->getStartedAt()->format('Y-m-d H:i'));
    }

    public function testUpdateIgnoresItselfWhenCheckingOverlaps(): void
    {
        $entry    = $this->factory->timeEntry($this->user, '2026-11-04 08:00', '2026-11-04 12:00');
        $original = $entry->getStartedAt();
        $entry->setStoppedAt(new DateTimeImmutable('2026-11-04 13:00'));

        self::assertFalse($this->service->update($entry, $original));
        $this->em->clear();
        self::assertSame('13:00', $this->em->find(TimeEntry::class, $entry->getId())->getStoppedAt()->format('H:i'));
    }

    public function testUpdateMovesTheStartOfARunningTimerAndKeepsItRunning(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:50', null);
        $original = $timer->getStartedAt();
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:10'));

        self::assertFalse($this->service->update($timer, $original));

        $this->em->clear();
        $timer = $this->em->find(TimeEntry::class, $timer->getId());
        self::assertSame('2026-11-05 08:10', $timer->getStartedAt()->format('Y-m-d H:i'));
        self::assertTrue($timer->isRunning());
    }

    public function testUpdateOfARunningTimerOnlyChecksTheAddedPartForOverlaps(): void
    {
        // A meeting entered in advance inside the timer's period is split around on stop, it does not block the edit
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:50', null);
        $this->factory->timeEntry($this->user, '2026-11-05 09:00', '2026-11-05 09:30');
        $original = $timer->getStartedAt();
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:10'));

        self::assertFalse($this->service->update($timer, $original));
        self::assertTrue($timer->isRunning());
        self::assertSame('08:10', $timer->getStartedAt()->format('H:i'));
    }

    public function testUpdateRejectsAStartOfARunningTimerMovedLaterIntoAnotherEntry(): void
    {
        // Stopping inside the meeting would otherwise record the same time twice
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 09:00', '2026-11-05 09:45');
        $original = $timer->getStartedAt();

        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 09:30'));
        self::assertSame('timer_start_overlaps', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);
        self::assertSame('08:00', $timer->getStartedAt()->format('H:i'), 'the rejected change is reverted');

        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 09:00'));
        self::assertSame('timer_start_overlaps', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);

        // Also when it is stopped at the same time: the start the user entered is not silently trimmed
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 09:30'));
        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 09:55'));
        self::assertSame('timer_start_overlaps', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);
        self::assertTrue($timer->isRunning(), 'the rejected change is reverted');

        // Right after the meeting is free
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 09:45'));
        self::assertFalse($this->service->update($timer, $original));
        self::assertTrue($timer->isRunning());
    }

    public function testUpdateRejectsAnInvalidStartOfARunningTimer(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:50', null);
        $this->factory->timeEntry($this->user, '2026-11-05 07:00', '2026-11-05 08:00');
        $original = $timer->getStartedAt();

        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 07:30'));
        self::assertSame('timer_start_overlaps', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);
        self::assertSame('08:50', $timer->getStartedAt()->format('H:i'), 'the rejected change is reverted');

        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 10:30'));
        self::assertSame('time_in_future', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);

        $timer->setStartedAt(new DateTimeImmutable('2026-09-30 08:00'));
        self::assertSame('month_not_editable', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);

        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:30'));
        self::assertSame('time_editing_disabled', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);
        // Admins (API) bypass the locks
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:30'));
        self::assertFalse($this->service->update($timer, $original, enforceLocks: false));

        $this->em->clear();
        $timer = $this->em->find(TimeEntry::class, $timer->getId());
        self::assertSame('08:30', $timer->getStartedAt()->format('H:i'));
        self::assertTrue($timer->isRunning());
    }

    public function testUpdateWithAnEndStopsARunningTimerLikeStopEarlier(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:50', null);
        $this->factory->timeEntry($this->user, '2026-11-05 09:00', '2026-11-05 09:30');
        $original = $timer->getStartedAt();
        $timer->setStartedAt(new DateTimeImmutable('2026-11-05 08:10'));
        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 09:45'));

        self::assertTrue($this->service->update($timer, $original), 'split around the meeting');

        $this->em->clear();
        $entries = $this->em->getRepository(TimeEntry::class)->findBy(['user' => $this->user], ['startedAt' => 'ASC']);
        self::assertSame(
            ['08:10-09:00', '09:00-09:30', '09:30-09:45'],
            array_map(static fn(TimeEntry $e) => $e->getStartedAt()->format('H:i') . '-' . $e->getStoppedAt()?->format('H:i'), $entries),
        );
    }

    public function testUpdateWithAnEndOfARunningTimerWithoutOverlapIsNotAdjusted(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $original = $timer->getStartedAt();
        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 09:30'));

        self::assertFalse($this->service->update($timer, $original));
        self::assertFalse($timer->isRunning());
    }

    public function testUpdateRejectsAnInvalidEndOfARunningTimer(): void
    {
        $timer = $this->factory->timeEntry($this->user, '2026-11-05 08:00', null);
        $this->factory->timeEntry($this->user, '2026-11-05 08:00', '2026-11-05 09:00');
        $original = $timer->getStartedAt();

        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 10:30'));
        self::assertSame('time_in_future', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);
        self::assertTrue($timer->isRunning(), 'the rejected change is reverted');

        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 07:30'));
        self::assertSame('timer_stop_before_start', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);

        $timer->setStoppedAt(new DateTimeImmutable('2026-11-05 08:30'));
        self::assertSame('time_range_fully_overlaps', $this->catchViolation(fn() => $this->service->update($timer, $original))->rule);

        $this->em->clear();
        self::assertTrue($this->em->find(TimeEntry::class, $timer->getId())->isRunning());
        self::assertCount(2, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $this->user]));
    }

    public function testDeleteRespectsLocks(): void
    {
        $old = $this->factory->timeEntry($this->user, '2026-08-03 08:00', '2026-08-03 12:00');
        $id  = $old->getId();

        $violation = $this->catchViolation(fn() => $this->service->delete($old));
        self::assertSame('month_not_editable', $violation->rule);
        self::assertSame(403, $violation->status);
        $this->em->clear();
        self::assertNotNull($old = $this->em->find(TimeEntry::class, $id));

        $this->service->delete($old, enforceLocks: false);
        $this->em->clear();
        self::assertNull($this->em->find(TimeEntry::class, $id));
    }

    private function entry(string $start, string $stop): TimeEntry
    {
        $entry = new TimeEntry();
        $entry->setUser($this->user);
        $entry->setStartedAt(new DateTimeImmutable($start));
        $entry->setStoppedAt(new DateTimeImmutable($stop));

        return $entry;
    }

    private function catchViolation(callable $fn): DomainRuleViolation
    {
        try {
            $fn();
        } catch (DomainRuleViolation $violation) {
            return $violation;
        }

        self::fail('Expected a DomainRuleViolation');
    }
}
