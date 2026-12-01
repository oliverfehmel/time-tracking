<?php

namespace App\Service;

use App\Entity\TimeEntry;
use App\Entity\User;
use App\Repository\TimeEntryRepository;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;

/**
 * Timer and time-entry writes shared by the UI and the API.
 *
 * `$enforceLocks` applies the edit locks of {@see TimeEditPolicy}. The UI always enforces them; the API skips them for
 * admins (see ADR 0001).
 */
final readonly class TimeEntryService
{
    public function __construct(
        private EntityManagerInterface $em,
        private TimeEntryRepository $repo,
        private TimeEntryOverlapResolver $overlapResolver,
        private TimeEditPolicy $policy,
        private ClockInterface $clock,
    ) {}

    /**
     * Starts the timer now — or at an earlier point in time $at (e.g. "I started at 8:00, forgot to clock in").
     * An earlier start must not lie in the future or inside existing entries. It changes recorded time like an edit,
     * so for regular users the edit locks apply.
     *
     * @throws DomainRuleViolation if a timer is already running, or on an invalid earlier start
     */
    public function start(User $user, ?DateTimeImmutable $at = null, bool $enforceLocks = true): TimeEntry
    {
        if ($this->repo->findRunningForUser($user)) {
            throw new DomainRuleViolation('timer_already_running', 'flash.timer_already_running', status: DomainRuleViolation::CONFLICT);
        }

        $now = $this->now();
        if ($at !== null) {
            $this->assertNotInFuture($at, $now);
            if ($enforceLocks) {
                $this->policy->assertCanEdit($at->setTime(0, 0));
            }
            if ($this->repo->findOverlappingForUser($user, $at, $now) !== []) {
                throw new DomainRuleViolation('timer_start_overlaps', 'flash.timer_start_overlaps', propertyPath: 'at');
            }
        }

        $entry = new TimeEntry();
        $entry->setUser($user);
        $entry->setStartedAt($at ?? $now);

        $this->em->persist($entry);
        $this->em->flush();

        return $entry;
    }

    /**
     * Stops the running timer now — or at an earlier point in time $at ("I forgot to stop, I left at 17:15").
     * Stopping in the past changes the entry like an edit: for regular users the edit locks apply, and overlaps with
     * entries recorded in the meantime are cut away like on update.
     *
     * @throws DomainRuleViolation if no timer is running, or on an invalid earlier end
     */
    public function stop(User $user, ?DateTimeImmutable $at = null, bool $enforceLocks = true): TimeEntry
    {
        $running = $this->repo->findRunningForUser($user);
        if (!$running) {
            throw new DomainRuleViolation('no_running_timer', 'flash.no_running_timer', status: DomainRuleViolation::CONFLICT);
        }

        if ($at === null) {
            $running->setStoppedAt($this->now());
            $this->em->flush();

            return $running;
        }

        $this->assertNotInFuture($at, $this->now());
        if ($at <= $running->getStartedAt()) {
            throw new DomainRuleViolation('timer_stop_before_start', 'flash.timer_stop_before_start', propertyPath: 'at');
        }

        $running->setStoppedAt($at);
        $this->update($running, $running->getStartedAt(), $enforceLocks);

        return $running;
    }

    /**
     * Persists a new entry. Overlaps with existing entries are cut away.
     *
     * @return bool whether the time range was adjusted to avoid an overlap
     * @throws DomainRuleViolation on edit locks or when the range is completely covered by existing entries
     */
    public function create(TimeEntry $entry, bool $enforceLocks = true): bool
    {
        if ($enforceLocks) {
            $this->policy->assertCanEdit($entry->getStartedAt()->setTime(0, 0));
        }

        $this->assertSingleRunning($entry);
        $adjusted = $this->resolveOverlaps($entry);

        $this->em->persist($entry);
        $this->em->flush();

        return $adjusted;
    }

    /**
     * Saves changes to an already managed entry.
     *
     * @param DateTimeImmutable $originalStart start before the change — its month must be editable, too
     * @return bool whether the time range was adjusted to avoid an overlap
     * @throws DomainRuleViolation on edit locks or when the range is completely covered by other entries
     */
    public function update(TimeEntry $entry, DateTimeImmutable $originalStart, bool $enforceLocks = true): bool
    {
        try {
            if ($enforceLocks) {
                $this->policy->assertCanEdit($originalStart->setTime(0, 0), $entry->getStartedAt()->setTime(0, 0));
            }

            $this->assertSingleRunning($entry);
            $adjusted = $this->resolveOverlaps($entry);
        } catch (DomainRuleViolation $violation) {
            // Do not leave the rejected change in the unit of work, a later flush would persist it.
            $this->em->refresh($entry);
            throw $violation;
        }

        $this->em->flush();

        return $adjusted;
    }

    /**
     * @throws DomainRuleViolation on edit locks
     */
    public function delete(TimeEntry $entry, bool $enforceLocks = true): void
    {
        if ($enforceLocks) {
            $this->policy->assertCanEdit($entry->getStartedAt()->setTime(0, 0));
        }

        $this->em->remove($entry);
        $this->em->flush();
    }

    /**
     * An entry without end is a running timer — a user may only have one (the entry form allows an empty end time).
     */
    private function assertSingleRunning(TimeEntry $entry): void
    {
        if ($entry->getStoppedAt() !== null) {
            return;
        }

        $running = $this->repo->findRunningForUser($entry->getUser());
        if ($running !== null && $running !== $entry) {
            throw new DomainRuleViolation('timer_already_running', 'flash.timer_already_running', status: DomainRuleViolation::CONFLICT);
        }
    }

    private function resolveOverlaps(TimeEntry $entry): bool
    {
        $start = $entry->getStartedAt();
        $end   = $entry->getStoppedAt();

        if (!$start instanceof DateTimeImmutable || !$end instanceof DateTimeImmutable) {
            return false;
        }

        $existing = $this->repo->findOverlappingForUser($entry->getUser(), $start, $end, $entry->getId() !== null ? $entry : null);
        if ($existing === []) {
            return false;
        }

        if (!$this->overlapResolver->resolve($entry, $existing, $this->now())) {
            throw new DomainRuleViolation('time_range_fully_overlaps', 'flash.time_range_fully_overlaps', propertyPath: 'startedAt');
        }

        return $entry->getStartedAt() != $start || $entry->getStoppedAt() != $end;
    }

    private function assertNotInFuture(DateTimeImmutable $at, DateTimeImmutable $now): void
    {
        if ($at > $now) {
            throw new DomainRuleViolation('time_in_future', 'flash.time_in_future', propertyPath: 'at');
        }
    }

    private function now(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now());
    }
}
