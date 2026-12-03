<?php

// src/Service/DashboardDataBuilder.php
namespace App\Service;

use App\Entity\AbsenceRequest;
use App\Entity\Settings;
use App\Entity\User;
use App\Repository\AbsenceQuotaRepository;
use App\Repository\AbsenceRequestRepository;
use App\Repository\AbsenceTypeRepository;
use App\Repository\HolidayRepository;
use App\Repository\SettingsRepository;
use App\Repository\TimeEntryRepository;
use App\Repository\WorkLocationRepository;
use App\Repository\WorkLocationTypeRepository;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

final class DashboardDataBuilder
{
    public function __construct(
        private readonly TimeEntryRepository $timeEntryRepo,
        private readonly TimeTrackingCalculator $calc,
        private readonly WorktimeSollCalculator $sollCalc,
        private readonly AbsenceTypeRepository $absenceTypeRepo,
        private readonly AbsenceRequestRepository $absenceRequestRepo,
        private readonly AbsenceQuotaRepository $absenceQuotaRepo,
        private readonly HolidayRepository $holidayRepo,
        private readonly AbsenceDayCalculator $dayCalc,
        private readonly SettingsRepository $settingsRepo,
        private readonly WorkLocationRepository $workLocationRepo,
        private readonly WorkLocationTypeRepository $workLocationTypeRepo,
        private readonly OvertimeBalanceCalculator $balanceCalc,
        private readonly ClockInterface $clock,
        private readonly TimeEditPolicy $editPolicy,
    ) {}

    public function build(User $user): array
    {
        $settings = $this->settingsRepo->getOrCreate();
        $now      = DateTimeImmutable::createFromInterface($this->clock->now());
        $today    = $now->setTime(0, 0);

        $timeData    = $this->buildTimeData($user, $now, $today, $settings);
        $absenceData = $this->buildAbsenceData($user, $now, $today);

        return array_merge($timeData, $absenceData);
    }

    /**
     * What the live dashboard checks its figures against (GET /time/running): the running entry, today's raw worked
     * seconds as of the server time "now" (Unix ms) and the break rule. The page reloads when they differ from what it
     * extrapolated, e.g. after the timer was stopped or its start edited elsewhere.
     *
     * @return array{entryId: ?int, now: int, todayRawSeconds: int, breakRule: list<array{afterSeconds: int, pauseMinutes: int}>}
     */
    public function liveStatus(User $user): array
    {
        $settings = $this->settingsRepo->getOrCreate();
        $now      = DateTimeImmutable::createFromInterface($this->clock->now());

        return [
            'entryId'         => $this->timeEntryRepo->findRunningForUser($user)?->getId(),
            'now'             => self::unixMillis($now),
            'todayRawSeconds' => $this->todayRawSeconds($user, $now),
            'breakRule'       => $this->calc->breakRule($settings),
        ];
    }

    /** Today's worked seconds up to $now, before the auto-pause */
    private function todayRawSeconds(User $user, DateTimeImmutable $now): int
    {
        $today    = $now->setTime(0, 0);
        // setTime(): where summer time starts at midnight, today begins at 01:00, tomorrow at 00:00 again
        $tomorrow = $today->modify('+1 day')->setTime(0, 0);

        return $this->calc->workedSecondsInRange($this->timeEntryRepo->findForUserBetween($user, $today, $tomorrow), $today, $tomorrow, $now);
    }

    private function buildTimeData(User $user, DateTimeImmutable $now, DateTimeImmutable $today, Settings $settings): array
    {
        $tomorrowStart = $today->modify('+1 day')->setTime(0, 0);
        $weekStart     = $today->modify('monday this week');
        $weekEnd       = $weekStart->modify('+7 days');
        $monthStart    = $today->modify('first day of this month')->setTime(0, 0);
        $monthEnd      = $monthStart->modify('+1 month');

        $todayRaw = $this->todayRawSeconds($user, $now);
        $todayNet = $this->calc->applyDailyBreakRuleSeconds($todayRaw, $settings);

        $weekEntries  = $this->timeEntryRepo->findForUserBetween($user, $weekStart, $weekEnd);
        $monthEntries = $this->timeEntryRepo->findForUserBetween($user, $monthStart, $monthEnd);

        $weekNet  = $this->calc->sumNetSecondsPerDay($weekEntries, $weekStart, $weekEnd, $now, $settings);
        $monthNet = $this->calc->sumNetSecondsPerDay($monthEntries, $monthStart, $monthEnd, $now, $settings);

        $weekSollEnd  = $weekEnd <= $tomorrowStart ? $weekEnd : $tomorrowStart;
        $monthSollEnd = $monthEnd <= $tomorrowStart ? $monthEnd : $tomorrowStart;
        $monthSoll    = $this->sollCalc->sollSecondsForRange($user, $monthStart, $monthSollEnd);
        // The same "now" as today's figures: otherwise the break could start between the two and skew the live balance
        $balance      = $this->balanceCalc->currentBalance($user, $settings, $now);

        $locationTypes = $this->workLocationTypeRepo->findActive();
        $running       = $this->timeEntryRepo->findRunningForUser($user);

        return [
            'running'             => $running,
            // The running timer's start can be corrected in the entry form ("edit" next to "since 08:50")
            'runningEditable'     => $running !== null
                && $this->editPolicy->isEditingAllowed()
                && $this->editPolicy->isMonthEditable($running->getStartedAt()->setTime(0, 0)),
            'live'                => $running === null ? null : [
                'entryId'               => $running->getId(),
                // An entry can be given a start ahead of now: it only counts from then on
                'startedAt'             => self::unixMillis($running->getStartedAt()),
                'renderedAt'            => self::unixMillis($now),
                // The page reloads at the user's local midnight: then "today" starts again at 0
                'dayEndsAt'             => self::unixMillis($tomorrowStart),
                'todayRawSeconds'       => $todayRaw,
                'breakRule'             => $this->calc->breakRule($settings),
                // Each figure minus today's net time; the client adds today's live net time back
                'weekBaseSeconds'       => $weekNet - $todayNet,
                'monthBaseSeconds'      => $monthNet - $todayNet,
                'monthDeltaBaseSeconds' => $monthNet - $monthSoll - $todayNet,
                // Today only counts towards the balance from the balance start on
                'balanceBaseSeconds'    => $balance === null || WorktimeSollCalculator::isBeforeBalanceStart($user, $today) ? null : $balance - $todayNet,
            ],
            'todayWorked'         => $this->calc->formatSeconds($todayNet),
            'weekIst'             => $this->calc->formatSeconds($weekNet),
            'weekSoll'            => $this->calc->formatSeconds($this->sollCalc->sollSecondsForRange($user, $weekStart, $weekSollEnd)),
            'monthIst'            => $this->calc->formatSeconds($monthNet),
            'monthSoll'           => $this->calc->formatSeconds($monthSoll),
            'monthDeltaSeconds'   => $monthNet - $monthSoll,
            'monthDelta'          => $this->calc->formatSignedSeconds($monthNet - $monthSoll),
            // Running overtime balance up to today: this year's, or with carry-over the overall one; null before it starts
            'balanceSeconds'      => $balance,
            'balance'             => $balance === null ? null : $this->calc->formatSignedSeconds($balance),
            'overtimeCarryOver'   => $settings->isOvertimeCarryOver(),
            'currentYear'         => (int) $today->format('Y'),
            'locationTypes'       => $locationTypes,
            'todayWorkLocation'   => !empty($locationTypes) ? $this->workLocationRepo->findForUserOnDate($user, $today) : null,
            'defaultLocationType' => !empty($locationTypes) ? $this->workLocationTypeRepo->findDefault() : null,
        ];
    }

    private static function unixMillis(DateTimeImmutable $time): int
    {
        return (int) $time->format('Uv');
    }

    private function buildAbsenceData(User $user, DateTimeImmutable $now, DateTimeImmutable $today): array
    {
        $year          = (int) $now->format('Y');
        $yearStart     = new DateTimeImmutable("$year-01-01")->setTime(0, 0);
        $nextYearStart = new DateTimeImmutable(($year + 1) . "-01-01")->setTime(0, 0);

        $holidayDates = $this->buildHolidayDates($user, $yearStart, $nextYearStart);
        $summaries    = $this->buildAbsenceSummaries($user, $year, $yearStart, $nextYearStart, $holidayDates);
        $navigation   = $this->buildAbsenceNavigation($user, $today);

        return array_merge(
            ['absenceSummaries' => $summaries, 'absenceRequestPending' => AbsenceRequest::STATUS_PENDING],
            $navigation,
        );
    }

    /** @return array<string,float> keyed by 'Y-m-d' → Feiertagsanteil */
    private function buildHolidayDates(User $user, DateTimeImmutable $yearStart, DateTimeImmutable $nextYearStart): array
    {
        return DayPortion::holidayMap(
            $this->holidayRepo->findForUsersInMonth([$user->getId()], $yearStart, $nextYearStart),
        );
    }

    private function buildAbsenceSummaries(
        User $user,
        int $year,
        DateTimeImmutable $yearStart,
        DateTimeImmutable $nextYearStart,
        array $holidayDates,
    ): array {
        $types      = $this->absenceTypeRepo->findActive();
        $quotaRows  = $this->absenceQuotaRepo->findForUserYear($user, $year);

        $quotaByTypeId = [];
        foreach ($quotaRows as $q) {
            $quotaByTypeId[$q->getType()->getId()] = $q;
        }

        $summaries = [];
        foreach ($types as $t) {
            $typeId    = $t->getId();
            $quotaDays = null;

            if ($t->requiresQuota()) {
                $quota     = $quotaByTypeId[$typeId] ?? null;
                $quotaDays = $quota?->getQuotaDays() ?? $t->getDefaultYearlyQuotaDays();
            }

            $summaries[$typeId] = [
                'type'          => $t,
                'quotaDays'     => $quotaDays,
                'approvedDays'  => 0.0,
                'pendingDays'   => 0.0,
                'remainingDays' => null,
            ];
        }

        $requests = $this->absenceRequestRepo->findForUserOverlappingRangeWithStatuses(
            $user, $yearStart, $nextYearStart,
            [AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING],
        );

        foreach ($requests as $r) {
            $typeId = $r->getType()->getId();
            if (!isset($summaries[$typeId])) {
                continue;
            }
            $days = $this->dayCalc->countWorkdaysForRequest($r, $yearStart, $nextYearStart, $holidayDates);

            if ($r->getStatus() === AbsenceRequest::STATUS_APPROVED) {
                $summaries[$typeId]['approvedDays'] += $days;
            } else {
                $summaries[$typeId]['pendingDays'] += $days;
            }
        }

        foreach ($summaries as &$s) {
            if ($s['quotaDays'] !== null) {
                $s['remainingDays'] = max(0.0, $s['quotaDays'] - $s['approvedDays']);
            }
        }
        unset($s);

        return array_values($summaries);
    }

    /**
     * Picks the request a dashboard card shows. $order > 0: the candidate fits better (later end, earlier start);
     * 0: equally good — this happens with two half days on the same day, and then a pending request wins, so a
     * partly approved day does not look approved.
     */
    private static function prefer(?AbsenceRequest $chosen, AbsenceRequest $candidate, int $order): AbsenceRequest
    {
        if ($chosen === null || $order > 0) {
            return $candidate;
        }

        $candidatePending = $candidate->getStatus() === AbsenceRequest::STATUS_PENDING;
        $chosenPending    = $chosen->getStatus() === AbsenceRequest::STATUS_PENDING;

        return $order === 0 && $candidatePending && !$chosenPending ? $candidate : $chosen;
    }

    private function buildAbsenceNavigation(User $user, DateTimeImmutable $today): array
    {
        $requests = $this->absenceRequestRepo->findForUserOverlappingRangeAllTypes(
            $user,
            $today->modify('-120 days'),
            $today->modify('+366 days'),
            [AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING],
        );

        $last    = null;
        $next    = null;
        $current = null;

        foreach ($requests as $r) {
            if ($r->getEndDate() < $today) {
                $last = self::prefer($last, $r, $last === null ? 1 : $r->getEndDate() <=> $last->getEndDate());
            } elseif ($r->getStartDate() > $today) {
                $next = self::prefer($next, $r, $next === null ? 1 : $next->getStartDate() <=> $r->getStartDate());
            } else {
                $current = self::prefer($current, $r, $current === null ? 1 : 0);
            }
        }

        return [
            'lastAbsence'    => $last,
            'nextAbsence'    => $next,
            'currentAbsence' => $current,
        ];
    }
}
