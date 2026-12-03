<?php

namespace App\Mcp\Tool;

use App\Entity\TimeEntry;
use App\Mcp\McpContext;
use App\Repository\SettingsRepository;
use App\Repository\TimeEntryRepository;
use App\Repository\WorkLocationRepository;
use App\Repository\WorkLocationTypeRepository;
use App\Service\OvertimeBalanceCalculator;
use App\Service\TimeEditPolicy;
use App\Service\TimeEntryService;
use App\Service\TimeTrackingCalculator;
use App\Service\WorktimeSollCalculator;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * Status overview and the timer — the tools for "I'm starting now" / "I forgot to stop, I left at 17:15".
 */
final readonly class TimerTools
{
    public function __construct(
        private McpContext $context,
        private TimeEntryRepository $entryRepo,
        private TimeEntryService $entryService,
        private TimeTrackingCalculator $calc,
        private WorktimeSollCalculator $sollCalc,
        private SettingsRepository $settingsRepo,
        private TimeEditPolicy $editPolicy,
        private WorkLocationRepository $locationRepo,
        private WorkLocationTypeRepository $locationTypeRepo,
        private WorkLocationTools $locationTools,
        private OvertimeBalanceCalculator $balanceCalc,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'get_status',
        title: 'Current status',
        description: 'Current date and time (in the time zone of the user, see timeZone — use it to resolve "today", "yesterday" or bare times), '
            . 'the caller and their permissions, the running timer, the worked/target time of today, this week and this month, '
            . 'and the overtime balance so far like the dashboard (overtimeBalance: this year, or with carryOver across the years; '
            . 'null while it only starts after this year). '
            . 'Call this first when you need the current date or whether a timer is running.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function status(): array
    {
        $user     = $this->context->user();
        $settings = $this->settingsRepo->getOrCreate();
        $now      = $this->context->now();
        $today    = $now->setTime(0, 0);
        // setTime(): where summer time starts at midnight, today begins at 01:00, tomorrow at 00:00 again
        $tomorrow = $today->modify('+1 day')->setTime(0, 0);

        $todayEntries = $this->entryRepo->findForUserBetween($user, $today, $tomorrow);
        $todayNet     = $this->calc->applyDailyBreakRuleSeconds(
            $this->calc->workedSecondsInRange($todayEntries, $today, $tomorrow, $now),
            $settings,
        );

        $period = function (\DateTimeImmutable $from, \DateTimeImmutable $to) use ($user, $now, $settings, $tomorrow): array {
            $ist  = $this->calc->sumNetSecondsPerDay($this->entryRepo->findForUserBetween($user, $from, $to), $from, $to, $now, $settings);
            // Target time is capped to today, like the dashboard and the year report
            $soll = $this->sollCalc->sollSecondsForRange($user, $from, min($to, $tomorrow));

            return ['worked' => $this->context->duration($ist), 'target' => $this->context->duration($soll), 'balance' => $this->context->signedDuration($ist - $soll)];
        };

        $weekStart  = $today->modify('monday this week');
        $monthStart = $today->modify('first day of this month')->setTime(0, 0);
        $running    = $this->entryRepo->findRunningForUser($user);
        $location   = $this->locationRepo->findForUserOnDate($user, $today);
        $balance    = $this->balanceCalc->currentBalance($user, $settings);

        return [
            'now'      => $now->format(McpContext::DATE_TIME),
            'weekday'  => $now->format('l'),
            'timeZone' => $now->getTimezone()->getName(),
            'user'     => ['id' => $user->getId(), 'name' => $user->getName(), 'admin' => $this->context->isAdmin()],
            'permissions' => [
                'write' => $this->canWrite(),
                // Regular users may only change past times (entries, earlier start/stop) while this is allowed
                'changePastTimes' => $this->context->canChangePastTimes(),
            ],
            'timer'    => $this->timer($running, $now),
            'today'    => [
                'date'         => $today->format('Y-m-d'),
                'worked'       => $this->context->duration($todayNet),
                // Like the year report: the default location only applies to days with time entries
                'workLocation' => $location?->getLocationType()->getName()
                    ?? ($todayEntries !== [] ? $this->locationTypeRepo->findDefault()?->getName() : null),
                'workLocationIsDefault' => $location === null,
            ],
            'week'     => $period($weekStart, $weekStart->modify('+7 days')),
            'month'    => $period($monthStart, $monthStart->modify('+1 month')),
            'overtimeBalance' => $balance === null ? null : $this->context->signedDuration($balance),
            'carryOver'       => $settings->isOvertimeCarryOver(),
            'halfDaysEnabled' => $settings->isHalfDaysEnabled(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'start_timer',
        title: 'Start timer',
        description: 'Starts the timer now, or at an earlier time today/on a given day when the user forgot to clock in '
            . '("I started at 8:00"). A bare time that would lie in the future means yesterday (shortly after midnight). '
            . 'Optionally sets today\'s work location at the same time. Fails if a timer is already running.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function start(
        #[Schema(description: 'Earlier start: "HH:MM" (today, or yesterday if that would be in the future) or "YYYY-MM-DD HH:MM". Omit to start now. Earlier times count as a change of past times (see get_status permissions).')]
        ?string $startTime = null,
        #[Schema(description: 'Work location for today, by name, key or id (see list_work_location_types), e.g. "Home Office".')]
        ?string $workLocation = null,
    ): array {
        $this->context->assertCanWrite();
        $user = $this->context->user();
        $at   = $startTime === null || trim($startTime) === '' ? null : $this->startOfTimer($startTime);
        $at   = $this->context->earlierTimeOrNull($at);

        $hasLocation = $workLocation !== null && trim($workLocation) !== '';
        if ($hasLocation) {
            $this->locationTools->findType($workLocation); // an unknown location fails before the timer starts
        }
        $this->editPolicy->isEditingAllowed(); // loads the settings row before the entity is touched

        $entry  = $this->context->run(fn() => $this->entryService->start($user, $at, $this->context->enforceLocks()));
        $result = ['timer' => $this->timer($entry, $this->context->now())];

        if ($hasLocation) {
            // The timer runs either way; report a refused location (e.g. edit lock) without failing the whole call
            try {
                $result['workLocation'] = $this->locationTools->set($workLocation, $entry->getStartedAt()->format('Y-m-d'));
            } catch (ToolCallException $e) {
                $result['workLocationError'] = $e->getMessage();
            }
        }

        return $result;
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'stop_timer',
        title: 'Stop timer',
        description: 'Stops the running timer now, or at an earlier time when the user forgot to stop it ("I left at 17:15"). '
            . 'A bare time refers to the day the timer was started; if that would be before the start (night shift), the next '
            . 'day is meant. If other entries were recorded within the timer\'s period, the timer is split around them, so no '
            . 'time is lost (split = true, all parts in "entries").',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function stop(
        #[Schema(description: 'Earlier end: "HH:MM" (on the start day of the timer, or the next day for a night shift) or "YYYY-MM-DD HH:MM". Omit to stop now. Earlier times count as a change of past times (see get_status permissions).')]
        ?string $endTime = null,
    ): array {
        $this->context->assertCanWrite();
        $user    = $this->context->user();
        $running = $this->entryRepo->findRunningForUser($user);
        $at      = null;

        if ($running !== null && $endTime !== null && trim($endTime) !== '') {
            $at = $this->context->earlierTimeOrNull($this->endOfRunningTimer($endTime, $running->getStartedAt()));
        }

        $entries = $this->context->run(fn() => $at === null
            ? $this->entryService->stop($user)
            : $this->entryService->stopEarlier($user, $at, $this->context->enforceLocks()));

        return [
            'stopped'     => TimeEntryTools::entry($entries[0], $this->context),
            'split'       => count($entries) > 1,
            'entries'     => array_map(fn(TimeEntry $e) => TimeEntryTools::entry($e, $this->context), $entries),
            'todayWorked' => $this->status()['today']['worked'],
        ];
    }

    /**
     * A bare "HH:MM" means the start day of the timer — or the next day if that would be before the start (a night
     * shift stopped in the morning) and the next day is not in the future.
     */
    private function endOfRunningTimer(string $value, \DateTimeImmutable $start): \DateTimeImmutable
    {
        // The time is checked on the day it ends up on (see TimeEntryTools::endAfter())
        $day = $start->setTime(0, 0);
        $end = $this->context->parseDateTime($value, $day, strict: false);
        if (McpContext::isBareTime($value) && $end <= $start) {
            $nextDay = $this->context->parseDateTime($value, $day->modify('+1 day'), strict: false);
            if ($this->context->earlierTimeOrNull($nextDay) === null || $nextDay <= $this->context->now()) {
                return $this->context->parseDateTime($value, $day->modify('+1 day'));
            }
        }

        return $this->context->parseDateTime($value, $day);
    }

    /**
     * A bare "HH:MM" means today — or yesterday if today's time would lie in the future ("I started at 23:30", said
     * shortly after midnight). Times less than a minute ahead mean "now" and stay as they are.
     */
    private function startOfTimer(string $value): \DateTimeImmutable
    {
        $today = $this->context->today();
        $start = $this->context->parseDateTime($value, $today, strict: false);
        if (McpContext::isBareTime($value) && $start > $this->context->now() && $this->context->earlierTimeOrNull($start) !== null) {
            return $this->context->parseDateTime($value, $today->modify('-1 day'));
        }

        return $this->context->parseDateTime($value, $today);
    }

    /**
     * @return array<string,mixed>
     */
    private function timer(?TimeEntry $running, \DateTimeImmutable $now): array
    {
        if ($running === null) {
            return ['running' => false];
        }

        return [
            'running'    => true,
            'entryId'    => $running->getId(),
            'startedAt'  => McpContext::formatDateTime($running->getStartedAt()),
            'runningFor' => $this->context->duration(max(0, $now->getTimestamp() - $running->getStartedAt()->getTimestamp())),
        ];
    }

    private function canWrite(): bool
    {
        try {
            $this->context->assertCanWrite();

            return true;
        } catch (ToolCallException) {
            return false;
        }
    }
}
