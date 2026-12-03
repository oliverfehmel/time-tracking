<?php

namespace App\Mcp\Tool;

use App\Entity\TimeEntry;
use App\Mcp\McpContext;
use App\Repository\TimeEntryRepository;
use App\Service\LocalDay;
use App\Service\TimeEditPolicy;
use App\Service\TimeEntryService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * Reading and correcting recorded time entries.
 */
final readonly class TimeEntryTools
{
    private const int MAX_DAYS    = 93;
    private const int MAX_ENTRIES = 500;
    /** A bare end time before the start means the next day only up to this entry length */
    private const int MAX_NIGHT_SHIFT_HOURS = 12;

    public function __construct(
        private McpContext $context,
        private TimeEntryRepository $repo,
        private TimeEntryService $service,
        private TimeEditPolicy $editPolicy,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public static function entry(TimeEntry $entry, McpContext $context): array
    {
        $start = $entry->getStartedAt();
        $stop  = $entry->getStoppedAt();

        return [
            'id'       => $entry->getId(),
            'start'    => McpContext::formatDateTime($start),
            'end'      => McpContext::formatDateTime($stop),
            'running'  => $stop === null,
            // gross duration, before break deductions
            'duration' => $stop === null ? null : $context->duration($stop->getTimestamp() - $start->getTimestamp()),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'list_time_entries',
        title: 'List time entries',
        description: 'Time entries touching the days from…to (inclusive, at most 93 days), oldest first, with gross durations. '
            . 'Defaults to today. At most 500 entries (truncated = true if there are more; ask for a shorter period). Use get_time_report for net worked time after break deductions and balances.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function list(
        #[Schema(description: 'First day, "YYYY-MM-DD", "today" or "yesterday"; default today')]
        ?string $from = null,
        #[Schema(description: 'Last day (inclusive); default = from')]
        ?string $to = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $user     = $this->context->targetUser($userId);
        $fromDay  = $this->context->parseDate($from);
        $toDay    = $to === null || trim($to) === '' ? $fromDay : $this->context->parseDate($to);
        if ($toDay < $fromDay || $fromDay->diff($toDay)->days >= self::MAX_DAYS) {
            throw new ToolCallException($this->context->trans('mcp.error.invalid_range', ['%days%' => self::MAX_DAYS]));
        }

        $entries = $this->repo->createQueryBuilder('t')
            ->andWhere('t.user = :u')->setParameter('u', $user)
            ->andWhere('(t.stoppedAt IS NULL OR t.stoppedAt > :from)')->setParameter('from', $fromDay)
            ->andWhere('t.startedAt < :to')->setParameter('to', LocalDay::next($toDay))
            ->orderBy('t.startedAt', SortDirection::Ascending)
            ->addOrderBy('t.id', SortDirection::Ascending)
            ->setMaxResults(self::MAX_ENTRIES + 1)
            ->getQuery()
            ->getResult();

        return [
            'userId'    => $user->getId(),
            'timeZone'  => McpContext::timeZoneName(),
            'from'      => $fromDay->format('Y-m-d'),
            'to'        => $toDay->format('Y-m-d'),
            'entries'   => array_map(fn(TimeEntry $e) => self::entry($e, $this->context), array_slice($entries, 0, self::MAX_ENTRIES)),
            'truncated' => count($entries) > self::MAX_ENTRIES,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'create_time_entry',
        title: 'Add a time entry',
        description: 'Records a finished work period, e.g. "add 13:00–17:30 yesterday". A bare end time not after the start '
            . 'means the next day if the entry stays within 12 hours (night shift "22:00–06:00"). Overlaps with existing entries are cut away '
            . '(adjusted = true); a period that is completely covered is rejected. Regular users can only change the current and '
            . 'previous month, and only while changing past times is allowed.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function create(
        #[Schema(description: 'Start: "HH:MM" (on date) or "YYYY-MM-DD HH:MM"')]
        string $start,
        #[Schema(description: 'End: "HH:MM" (on date, or the next day for a night shift of up to 12 hours) or "YYYY-MM-DD HH:MM"; must be after start')]
        string $end,
        #[Schema(description: 'Day for bare times, "YYYY-MM-DD", "today" or "yesterday"; default today')]
        ?string $date = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $this->context->assertCanWrite();
        $user = $this->context->targetUser($userId);
        $day  = $this->context->parseDate($date);

        $entry = new TimeEntry();
        $entry->setUser($user);
        $startAt = $this->context->parseDateTime($start, $day);
        $entry->setStartedAt($startAt);
        $entry->setStoppedAt($this->endAfter($startAt, $end, $day));
        $this->assertOrder($entry);
        $this->editPolicy->isEditingAllowed(); // loads the settings row before the entity is touched

        $adjusted = $this->context->run(fn() => $this->service->create($entry, $this->context->enforceLocks()));

        return ['entry' => self::entry($entry, $this->context), 'adjusted' => $adjusted, 'timeZone' => McpContext::timeZoneName()];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'update_time_entry',
        title: 'Change a time entry',
        description: 'Changes start and/or end of a finished entry (ids from list_time_entries). Bare times refer to the entry\'s day; '
            . 'a bare end time not after the start means the next day (night shift of up to 12 hours). Same rules as create_time_entry. A running timer can only '
            . 'be stopped with stop_timer.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function update(
        int $id,
        #[Schema(description: 'New start: "HH:MM" (entry\'s day) or "YYYY-MM-DD HH:MM"')]
        ?string $start = null,
        #[Schema(description: 'New end: "HH:MM" (entry\'s day) or "YYYY-MM-DD HH:MM"')]
        ?string $end = null,
    ): array {
        $this->context->assertCanWrite();
        $entry = $this->context->ensureAccess($this->repo->find($id));
        if ($entry->isRunning()) {
            throw new ToolCallException($this->context->trans('mcp.error.running_entry'));
        }
        // Bare times mean the owner's local times — the ones list_time_entries showed for them
        $this->context->switchToOwner($entry->getUser());

        $originalStart = McpContext::local($entry->getStartedAt());
        $day           = $originalStart->setTime(0, 0);
        $newStart      = $start === null || trim($start) === '' ? $originalStart : $this->context->parseDateTime($start, $day);
        $newEnd        = $end === null || trim($end) === '' ? $entry->getStoppedAt() : $this->endAfter($newStart, $end, $day);
        $this->editPolicy->isEditingAllowed();

        if ($newEnd !== null && $newEnd <= $newStart) {
            throw new ToolCallException($this->context->trans('mcp.error.end_before_start'));
        }

        $entry->setStartedAt($newStart);
        $entry->setStoppedAt($newEnd);

        $adjusted = $this->context->run(fn() => $this->service->update($entry, $originalStart, $this->context->enforceLocks()));

        return ['entry' => self::entry($entry, $this->context), 'adjusted' => $adjusted, 'timeZone' => McpContext::timeZoneName()];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'delete_time_entry',
        title: 'Delete a time entry',
        description: 'Deletes a time entry (ids from list_time_entries). Deleting a running entry discards the timer. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function delete(int $id): array
    {
        $this->context->assertCanWrite();
        $entry   = $this->context->ensureAccess($this->repo->find($id));
        $this->context->switchToOwner($entry->getUser());
        $deleted = self::entry($entry, $this->context);

        $this->context->run(fn() => $this->service->delete($entry, $this->context->enforceLocks()));

        return ['deleted' => $deleted, 'timeZone' => McpContext::timeZoneName()];
    }

    /**
     * A bare end time that is not after the start means the next day if that makes a plausible shift (night shift
     * "22:00–06:00"); otherwise it stays as it is and fails as "end before start" — a typo must not become a 22-hour entry.
     * The time is checked on the day it ends up on (02:30 exists the morning after the switch to summer time, not on it).
     */
    private function endAfter(\DateTimeImmutable $start, string $input, \DateTimeImmutable $day): \DateTimeImmutable
    {
        $end = $this->context->parseDateTime($input, $day, strict: false);
        if (McpContext::isBareTime($input) && $end <= $start) {
            $nextDay = $day->modify('+1 day');
            $candidate = $this->context->parseDateTime($input, $nextDay, strict: false);
            if ($candidate->getTimestamp() - $start->getTimestamp() <= self::MAX_NIGHT_SHIFT_HOURS * 3600) {
                return $this->context->parseDateTime($input, $nextDay);
            }
        }

        return $this->context->parseDateTime($input, $day);
    }

    private function assertOrder(TimeEntry $entry): void
    {
        if ($entry->getStoppedAt() !== null && $entry->getStoppedAt() <= $entry->getStartedAt()) {
            throw new ToolCallException($this->context->trans('mcp.error.end_before_start'));
        }
    }
}
