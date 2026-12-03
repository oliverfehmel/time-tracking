<?php

namespace App\Service;

use App\Entity\Settings;
use App\Entity\TimeEntry;
use DateTimeImmutable;

final class TimeTrackingCalculator
{
    /**
     * @param TimeEntry[] $entries
     */
    public function workedSecondsInRange(array $entries, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): int
    {
        $sum = 0;

        foreach ($entries as $e) {
            $start = $e->getStartedAt();
            $end = $e->getStoppedAt() ?? $now;

            // Clip auf Range
            if ($end <= $from || $start >= $to) {
                continue;
            }
            $clipStart = $start < $from ? $from : $start;
            $clipEnd = $end > $to ? $to : $end;

            $sum += max(0, $clipEnd->getTimestamp() - $clipStart->getTimestamp());
        }

        return $sum;
    }

    /**
     * The auto-pause of a day, longest threshold first: more than afterSeconds worked → pauseMinutes off. The live
     * dashboard applies the same rule on the client.
     *
     * @return list<array{afterSeconds: int, pauseMinutes: int}>
     */
    public function breakRule(Settings $settings): array
    {
        return [
            ['afterSeconds' => 9 * 3600, 'pauseMinutes' => $settings->getAutoPauseAfterNineHours()],
            ['afterSeconds' => 6 * 3600, 'pauseMinutes' => $settings->getAutoPauseAfterSixHours()],
        ];
    }

    /**
     * Pausenabzug pro Tag auf Sekundenbasis, see breakRule()
     * >6h => -30 min, >9h => -45 min
     */
    public function applyDailyBreakRuleSeconds(int $workedSeconds, Settings $settings): int
    {
        foreach ($this->breakRule($settings) as $step) {
            if ($workedSeconds > $step['afterSeconds']) {
                return max(0, $workedSeconds - $step['pauseMinutes'] * 60);
            }
        }
        return $workedSeconds;
    }

    public function formatSeconds(int $seconds): string
    {
        $minutes = intdiv($seconds, 60);
        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return sprintf('%d:%02d', $h, $m);
    }

    public function formatSignedSeconds(int $seconds): string
    {
        $sign = $seconds < 0 ? '-' : '+';
        $abs = abs($seconds);

        return $sign . $this->formatSeconds($abs);
    }

    /**
     * Net worked seconds of [from, to): the break rule applied per day, see workedSecondsPerDay().
     *
     * @param list<TimeEntry|array{startedAt: DateTimeImmutable, stoppedAt: ?DateTimeImmutable}> $entries
     */
    public function sumNetSecondsPerDay(
        array $entries,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        DateTimeImmutable $now,
        Settings $settings,
    ): int {
        $sum = 0;
        foreach ($this->workedSecondsPerDay($entries, $from, $to, $now) as $raw) {
            $sum += $this->applyDailyBreakRuleSeconds($raw, $settings);
        }
        return $sum;
    }

    /**
     * Raw worked seconds per day of [from, to) — from at midnight, days in its time zone —, keyed by 'Y-m-d';
     * days without work are missing. Linear in the entries, so it also suits ranges of several years. Takes entities or
     * the plain intervals of TimeEntryRepository::findIntervalsForUserBetween().
     *
     * @param list<TimeEntry|array{startedAt: DateTimeImmutable, stoppedAt: ?DateTimeImmutable}> $entries
     * @return array<string,int>
     */
    public function workedSecondsPerDay(array $entries, DateTimeImmutable $from, DateTimeImmutable $to, DateTimeImmutable $now): array
    {
        $zone   = $from->getTimezone();
        $perDay = [];

        foreach ($entries as $e) {
            [$startedAt, $stoppedAt] = $e instanceof TimeEntry ? [$e->getStartedAt(), $e->getStoppedAt()] : [$e['startedAt'], $e['stoppedAt']];
            $start = max($startedAt, $from);
            $end   = min($stoppedAt ?? $now, $to);

            for ($day = $start->setTimezone($zone)->setTime(0, 0); $day < $end; $day = $next) {
                // setTime(): where summer time starts at midnight, the day begins at 01:00, the next one at 00:00 again
                $next    = $day->modify('+1 day')->setTime(0, 0);
                $seconds = min($end, $next)->getTimestamp() - max($start, $day)->getTimestamp();
                if ($seconds > 0) {
                    $key          = $day->format('Y-m-d');
                    $perDay[$key] = ($perDay[$key] ?? 0) + $seconds;
                }
            }
        }

        return $perDay;
    }

    public function isEditableMonth(DateTimeImmutable $date, DateTimeImmutable $now): bool
    {
        $month   = $date->format('Y-m');
        $current = $now->format('Y-m');
        $prev    = $now->modify('first day of this month')->modify('-1 month')->format('Y-m');

        return $month === $current || $month === $prev;
    }
}
