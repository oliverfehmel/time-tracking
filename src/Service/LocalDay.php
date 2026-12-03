<?php

namespace App\Service;

use DateTimeImmutable;
use DateTimeInterface;

/**
 * Day boundaries in the time zone of the given value. Where summer time starts at midnight (e.g. America/Santiago,
 * America/Havana, Asia/Beirut), 00:00 does not exist on the switch day: PHP moves it to 01:00, and relative formats
 * ("+1 day", "+1 month", "first day of …") keep that 01:00 on the day they lead to — whose midnight exists, so the
 * boundary would be an hour late. These helpers do their calendar arithmetic at noon (never in a gap) and only then
 * go to the start of the day.
 */
final class LocalDay
{
    /** The first moment of the calendar day of $at in its zone: midnight, or the end of a gap that begins at midnight */
    public static function start(DateTimeInterface $at): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTime(0, 0);
    }

    /** The start of the next calendar day (the exclusive end of the day of $at) */
    public static function next(DateTimeInterface $at): DateTimeImmutable
    {
        return self::shift($at, '+1 day');
    }

    /**
     * The start of the day a date-only relative format leads to from the day of $at, e.g. '-1 day', '+7 days',
     * '+1 month', 'monday this week', 'first day of this month'.
     */
    public static function shift(DateTimeInterface $at, string $modifier): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($at)->setTime(12, 0)->modify($modifier)->setTime(0, 0);
    }
}
