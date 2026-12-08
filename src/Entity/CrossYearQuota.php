<?php

namespace App\Entity;

use DateTimeImmutable;

/**
 * Which year's quota an absence spanning New Year is charged to — configured in the general settings.
 * Only the quota depends on it; Soll and the overtime balance always count each day in its own year.
 */
enum CrossYearQuota: string
{
    /** Each year is charged with the days that fall into it */
    case PerDay    = 'per_day';
    /** The whole absence counts in the year it starts */
    case StartYear = 'start_year';
    /** The whole absence counts in the year it ends */
    case EndYear   = 'end_year';

    /**
     * The days of [start, end] (inclusive) charged to the quota of $year, null if none.
     *
     * @return array{DateTimeImmutable, DateTimeImmutable}|null
     */
    public function rangeInYear(DateTimeImmutable $start, DateTimeImmutable $end, int $year): ?array
    {
        if ($end < $start || !in_array($year, $this->years($start, $end), true)) {
            return null;
        }

        if ($this !== self::PerDay) {
            return [$start, $end];
        }

        return [
            max($start, new DateTimeImmutable(sprintf('%04d-01-01', $year))),
            min($end, new DateTimeImmutable(sprintf('%04d-12-31', $year))),
        ];
    }

    /**
     * The years whose quota [start, end] is charged to.
     *
     * @return list<int>
     */
    public function years(DateTimeImmutable $start, DateTimeImmutable $end): array
    {
        $startYear = (int) $start->format('Y');
        $endYear   = (int) $end->format('Y');

        return match ($this) {
            self::PerDay    => $end < $start ? [] : range($startYear, $endYear),
            self::StartYear => [$startYear],
            self::EndYear   => [$endYear],
        };
    }

    public function label(): string
    {
        return 'settings.cross_year_quota.' . $this->value;
    }
}
