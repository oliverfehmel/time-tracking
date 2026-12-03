<?php

namespace App\Service;

use App\Entity\Settings;
use App\Entity\User;
use App\Repository\AbsenceRequestRepository;
use App\Repository\HolidayRepository;
use App\Repository\TimeEntryRepository;
use App\Entity\WorkLocationType;
use App\Repository\WorkLocationRepository;
use App\Repository\WorkLocationTypeRepository;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;

final class UserYearReportBuilder
{
    public function __construct(
        private readonly TimeEntryRepository $timeEntryRepo,
        private readonly HolidayRepository $holidayRepo,
        private readonly AbsenceRequestRepository $absenceRepo,
        private readonly WorkLocationRepository $workLocationRepo,
        private readonly WorkLocationTypeRepository $workLocationTypeRepo,
        private readonly TimeTrackingCalculator $calc,
        private readonly WorktimeSollCalculator $sollCalc,
        private readonly OvertimeBalanceCalculator $balanceCalc,
        private readonly ClockInterface $clock = new Clock(),
    ) {}

    /**
     * The months of the year plus its total. Each month carries balanceSeconds/balance: the running overtime balance
     * at its end (null before the balance starts, see OvertimeBalanceCalculator::startOfYear()).
     *
     * @return array{months: list<array<string,mixed>>, total: array<string,mixed>}
     */
    public function report(User $user, int $year, Settings $settings): array
    {
        $months  = $this->build($user, $year, $settings);
        $start   = $this->balanceCalc->startOfYear($user, $year, $settings);
        $sums    = $this->addRunningBalance($months, $start);
        $running = $sums['balance'] ?? null;
        $ist     = array_sum(array_column($months, 'istSeconds'));
        $soll    = array_sum(array_column($months, 'sollSeconds'));

        return [
            'months' => $months,
            'total'  => [
                'istSeconds'     => $ist,
                'sollSeconds'    => $soll,
                'deltaSeconds'   => $ist - $soll,
                'ist'            => $this->calc->formatSeconds($ist),
                'soll'           => $this->calc->formatSeconds($soll),
                'delta'          => $this->calc->formatSignedSeconds($ist - $soll),
                'carryOver'      => $settings->isOvertimeCarryOver(),
                // Where the running balance starts: 1 January, or the user's balance start inside the year
                'balanceStart'   => $start?->day,
                // The balance starts on the user's own balance start (opening balance), not with the previous years
                'userStart'      => $start !== null && $start->isUserStart,
                'openingSeconds' => $start?->seconds,
                'opening'        => $start === null ? null : $this->calc->formatSignedSeconds($start->seconds),
                // Balance at the end of the year — up to today, since Soll is capped to today
                'balanceSeconds' => $running,
                'balance'        => $running === null ? null : $this->calc->formatSignedSeconds($running),
                // Ist/Soll/Δ from the balance start on (the year summary: opening + delta = balance); null before it
                'sinceStart'     => $sums === null ? null : [
                    'istSeconds'   => $sums['ist'],
                    'sollSeconds'  => $sums['soll'],
                    'deltaSeconds' => $sums['ist'] - $sums['soll'],
                    'ist'          => $this->calc->formatSeconds($sums['ist']),
                    'soll'         => $this->calc->formatSeconds($sums['soll']),
                    'delta'        => $this->calc->formatSignedSeconds($sums['ist'] - $sums['soll']),
                ],
            ],
        ];
    }

    /**
     * Adds the running balance at the end of each month, starting at $start; returns the balance at the end of the year
     * and Ist/Soll from the start on — null if the balance does not start in this year.
     *
     * @param list<array<string,mixed>> $months
     * @return array{balance: int, ist: int, soll: int}|null
     */
    private function addRunningBalance(array &$months, ?BalanceStart $start): ?array
    {
        $startKey = $start?->day->format('Y-m-d');
        $sums     = null;

        foreach ($months as &$month) {
            foreach ($month['days'] as $day) {
                if ($day['date']->format('Y-m-d') === $startKey) {
                    $sums = ['balance' => $start->seconds, 'ist' => 0, 'soll' => 0];
                }
                if ($sums !== null) {
                    $sums['balance'] += $day['deltaSeconds'];
                    $sums['ist']     += $day['netSeconds'];
                    $sums['soll']    += $day['sollSeconds'];
                }
            }
            $month['balanceSeconds'] = $sums['balance'] ?? null;
            $month['balance']        = $sums === null ? null : $this->calc->formatSignedSeconds($sums['balance']);
        }
        unset($month);

        return $sums;
    }

    /**
     * The months of the year without the running balance — see report().
     *
     * @return list<array<string,mixed>>
     */
    public function build(User $user, int $year, Settings $settings): array
    {
        $now       = DateTimeImmutable::createFromInterface($this->clock->now());
        $yearStart = new DateTimeImmutable(sprintf('%04d-01-01 00:00:00', $year));
        $yearEnd   = $yearStart->modify('+1 year');

        $entries            = $this->timeEntryRepo->findForUserBetween($user, $yearStart, $yearEnd);
        $holidaySet         = $this->buildHolidaySet($user, $yearStart, $yearEnd);
        $absenceSets        = $this->buildAbsenceSets($user, $yearStart, $yearEnd);
        $workLocationMap    = $this->workLocationRepo->buildTypeMapForUser($user, $yearStart, $yearEnd);
        $defaultLocationType = $this->workLocationTypeRepo->findDefault();
        $byMonthDay         = $this->groupEntriesByMonthDay($entries);

        $months = [];
        for ($m = 1; $m <= 12; $m++) {
            $months[] = $this->buildMonth($user, $year, $m, $entries, $byMonthDay, $holidaySet, $absenceSets, $workLocationMap, $defaultLocationType, $settings, $now);
        }

        return $months;
    }

    // --- Lookup-Set-Builder ---

    /** @return array<string,float> keyed by 'Y-m-d' → Feiertagsanteil */
    private function buildHolidaySet(User $user, DateTimeImmutable $yearStart, DateTimeImmutable $yearEnd): array
    {
        return DayPortion::holidayMap($this->holidayRepo->findForUserBetween($user, $yearStart, $yearEnd));
    }

    /**
     * @return array{absenceSet: array<string,float>, absenceInfoSet: array<string,array{typeName:string,typeKey:string}>}
     */
    private function buildAbsenceSets(User $user, DateTimeImmutable $yearStart, DateTimeImmutable $yearEnd): array
    {
        $absenceSet     = [];
        $absenceInfoSet = [];

        foreach ($this->absenceRepo->findApprovedForUserBetween($user, $yearStart, $yearEnd) as $a) {
            $before = $absenceSet;
            DayPortion::addAbsence($absenceSet, $a, $yearStart, $yearEnd);

            foreach (array_keys(array_diff_assoc($absenceSet, $before)) as $key) {
                $typeName = $a->getType()->getName();
                if (isset($absenceInfoSet[$key]) && $absenceInfoSet[$key]['typeName'] !== $typeName) {
                    // zwei halbe Abwesenheiten unterschiedlichen Typs am selben Tag
                    $typeName = $absenceInfoSet[$key]['typeName'] . ' / ' . $typeName;
                }
                $absenceInfoSet[$key] = [
                    'typeName' => $typeName,
                    'typeKey'  => $absenceInfoSet[$key]['typeKey'] ?? $a->getType()->getKeyName(),
                ];
            }
        }

        return compact('absenceSet', 'absenceInfoSet');
    }

    private function groupEntriesByMonthDay(array $entries): array
    {
        // Local days of the current zone: loaded values may still carry the zone they were read in
        $zone = new DateTimeZone(date_default_timezone_get());
        $map  = [];
        foreach ($entries as $e) {
            $start = $e->getStartedAt()->setTimezone($zone);
            $map[$start->format('Y-m')][$start->format('Y-m-d')][] = $e;
        }
        return $map;
    }

    private function buildMonth(
        User $user,
        int $year,
        int $m,
        array $allEntries,
        array $byMonthDay,
        array $holidaySet,
        array $absenceSets,
        array $workLocationMap,
        ?WorkLocationType $defaultLocationType,
        Settings $settings,
        DateTimeImmutable $now,
    ): array {
        $monthStart = new DateTimeImmutable(sprintf('%04d-%02d-01 00:00:00', $year, $m));
        $monthEnd   = $monthStart->modify('+1 month');
        $monthKey   = $monthStart->format('Y-m');

        $daysWithEntries  = $byMonthDay[$monthKey] ?? [];
        ksort($daysWithEntries);

        $tomorrow         = $now->setTime(0, 0)->modify('+1 day');
        $sollEnd          = $monthEnd <= $tomorrow ? $monthEnd : $tomorrow;
        $monthSollSeconds = $monthStart < $tomorrow
            ? $this->sollCalc->sollSecondsForRange($user, $monthStart, $sollEnd)
            : 0;
        $monthIstSeconds  = 0;
        $dayRows          = [];

        for ($day = $monthStart; $day < $monthEnd; $day = $day->modify('+1 day')) {
            $row              = $this->buildDayRow($user, $day, $allEntries, $daysWithEntries, $holidaySet, $absenceSets, $workLocationMap, $defaultLocationType, $settings, $now);
            $monthIstSeconds += $row['netSeconds'];
            $dayRows[]        = $row;
        }

        $monthDelta = $monthIstSeconds - $monthSollSeconds;

        return [
            'key'          => $monthKey,
            'label'        => $monthStart->format('F Y'),
            'start'        => $monthStart,
            'ist'          => $this->calc->formatSeconds($monthIstSeconds),
            'soll'         => $this->calc->formatSeconds($monthSollSeconds),
            'delta'        => $this->calc->formatSignedSeconds($monthDelta),
            'deltaSeconds' => $monthDelta,
            'istSeconds'   => $monthIstSeconds,
            'sollSeconds'  => $monthSollSeconds,
            'days'         => $dayRows,
            'hasWork'      => $monthIstSeconds > 0,
            'editable'     => $this->calc->isEditableMonth($monthStart, $now),
        ];
    }

    private function buildDayRow(
        User $user,
        DateTimeImmutable $day,
        array $allEntries,
        array $daysWithEntries,
        array $holidaySet,
        array $absenceSets,
        array $workLocationMap,
        ?WorkLocationType $defaultLocationType,
        Settings $settings,
        DateTimeImmutable $now,
    ): array {
        $dayStart  = $day->setTime(0, 0);
        // setTime(): where summer time starts at midnight, that day begins at 01:00, the next one at 00:00 again
        $dayEnd    = $dayStart->modify('+1 day')->setTime(0, 0);
        $dayKey    = $dayStart->format('Y-m-d');
        $dow       = (int) $dayStart->format('N');

        $isWorkday       = $dow <= 5;
        $holidayFraction = $holidaySet[$dayKey] ?? 0.0;
        $absenceFraction = $absenceSets['absenceSet'][$dayKey] ?? 0.0;
        $isHoliday       = $holidayFraction > 0;
        $isAbsence       = $absenceFraction > 0;
        $workFraction    = $isWorkday ? DayPortion::workFraction($holidayFraction, $absenceFraction) : 0.0;

        $isFuture       = $dayStart > $now->setTime(0, 0);
        // Like WorktimeSollCalculator: no Soll in the future or before the user's balance start
        $daySollSeconds = !$isFuture && !WorktimeSollCalculator::isBeforeBalanceStart($user, $dayStart)
            ? (int) round($workFraction * $user->getDailyWorkMinutes() * 60)
            : 0;

        $raw = $this->calc->workedSecondsInRange($allEntries, $dayStart, $dayEnd, $now);
        $net = $this->calc->applyDailyBreakRuleSeconds($raw, $settings);

        [$firstStart, $lastEnd] = $this->extractDayStartEnd($daysWithEntries[$dayKey] ?? [], $dayStart, $dayEnd, $now);

        $absenceInfo  = $absenceSets['absenceInfoSet'][$dayKey] ?? null;
        $dayDelta     = $net - $daySollSeconds;
        $isRealWorkday = $workFraction > 0;
        $hasEntries    = !empty($daysWithEntries[$dayKey] ?? []);
        $workLocation  = $workLocationMap[$dayKey] ?? ($isRealWorkday && $hasEntries ? $defaultLocationType : null);

        return [
            'date'              => $dayStart,
            'start'             => $firstStart,
            'end'               => $lastEnd,
            'ist'               => $this->calc->formatSeconds($net),
            'soll'              => $this->calc->formatSeconds($daySollSeconds),
            'delta'             => $this->calc->formatSignedSeconds($dayDelta),
            'deltaSeconds'      => $dayDelta,
            'netSeconds'        => $net,
            'sollSeconds'       => $daySollSeconds,
            'isWorkday'         => $isWorkday,
            'holidayFraction'   => $holidayFraction,
            'absenceFraction'   => $absenceFraction,
            // Chargeable absence of this day (what the quota counts): 0 on weekends, reduced by holidays
            'absenceDays'       => $isWorkday ? DayPortion::chargeableFraction($holidayFraction, $absenceFraction) : 0.0,
            'rowClass'          => $this->buildRowClass($isWorkday, $isHoliday, $isAbsence, empty($daysWithEntries[$dayKey] ?? [])),
            'editable'          => $this->calc->isEditableMonth($dayStart, $now),
            'holiday'           => $isHoliday,
            'holidayHalf'       => $isHoliday && $holidayFraction < DayPortion::FULL,
            'absence'           => $isAbsence,
            'absenceHalf'       => $isAbsence && $absenceFraction < DayPortion::FULL,
            'workFraction'      => $workFraction,
            'absenceTypeName'   => $absenceInfo['typeName'] ?? null,
            'absenceTypeKey'    => $absenceInfo['typeKey'] ?? null,
            'workLocationName'  => $workLocation?->getName(),
            'workLocationIcon'  => $workLocation?->getIcon(),
        ];
    }

    private function extractDayStartEnd(
        array $dayEntries,
        DateTimeImmutable $dayStart,
        DateTimeImmutable $dayEnd,
        DateTimeImmutable $now,
    ): array {
        if (empty($dayEntries)) {
            return [null, null];
        }

        $startTimes = [];
        $endTimes   = [];

        foreach ($dayEntries as $e) {
            $s            = $e->getStartedAt();
            $startTimes[] = $s < $dayStart ? $dayStart : $s;
            $endTimes[]   = min($e->getStoppedAt() ?? $now, $dayEnd);
        }

        usort($startTimes, fn($a, $b) => $a <=> $b);
        usort($endTimes, fn($a, $b) => $a <=> $b);

        $zone = new DateTimeZone(date_default_timezone_get());

        return [$startTimes[0]->setTimezone($zone), end($endTimes)->setTimezone($zone)];
    }

    private function buildRowClass(bool $isWorkday, bool $isHoliday, bool $isAbsence, bool $isEmpty): string
    {
        $class = 'tt-day ' . ($isWorkday ? 'tt-day--workday' : 'tt-day--offday');

        if ($isHoliday) $class .= ' tt-day--holiday';
        if ($isAbsence) $class .= ' tt-day--absence';
        if ($isEmpty)   $class .= ' tt-day--empty';

        return $class;
    }
}
