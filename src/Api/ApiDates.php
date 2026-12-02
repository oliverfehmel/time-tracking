<?php

namespace App\Api;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Date formats of the API: dates as `YYYY-MM-DD`, points in time as RFC 3339 with offset (app time zone on output,
 * any offset on input).
 */
final class ApiDates
{
    public const string DATE      = 'Y-m-d';
    public const string DATE_TIME = DateTimeInterface::RFC3339;

    public static function date(?DateTimeInterface $date): ?string
    {
        return $date?->format(self::DATE);
    }

    public static function dateTime(?DateTimeInterface $dateTime): ?string
    {
        return $dateTime === null
            ? null
            : DateTimeImmutable::createFromInterface($dateTime)->setTimezone(self::appTimeZone())->format(self::DATE_TIME);
    }

    /**
     * Parses a real calendar date `YYYY-MM-DD` to midnight in the app time zone; null for anything else
     * (including '' — which `new DateTimeImmutable()` would silently turn into today).
     */
    public static function tryParseDate(string $value): ?DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!' . self::DATE, $value, self::appTimeZone());

        return $parsed !== false && $parsed->format(self::DATE) === $value ? $parsed : null;
    }

    /**
     * Like {@see self::tryParseDate()} for values that were already validated.
     */
    public static function parseDate(string $value): DateTimeImmutable
    {
        return self::tryParseDate($value) ?? throw new \InvalidArgumentException(sprintf('"%s" is not a YYYY-MM-DD date.', $value));
    }

    /**
     * Parses an RFC 3339 point in time with offset (`Z` or `±hh:mm`, optional fractional seconds, e.g. the output of
     * JavaScript's toISOString()), converted to the app time zone and truncated to whole seconds (entities store
     * wall-clock times without fractions). Returns null for anything else.
     */
    public static function tryParseDateTime(string $value): ?DateTimeImmutable
    {
        // Offsets as RFC 3339 allows them (hour 00-23, minute 00-59): PHP would accept e.g. +99:99 and shift the time
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-](?:[01]\d|2[0-3]):[0-5]\d)$/i', $value) !== 1) {
            return null;
        }

        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s' . (str_contains($value, '.') ? '.u' : '') . 'P', strtoupper($value));
        $errors = DateTimeImmutable::getLastErrors();
        if ($parsed === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            return null;
        }

        $parsed = $parsed->setTimezone(self::appTimeZone());

        return $parsed->setTime((int) $parsed->format('H'), (int) $parsed->format('i'), (int) $parsed->format('s'));
    }

    /**
     * Like {@see self::tryParseDateTime()} for values that were already validated.
     */
    public static function parseDateTime(string $value): DateTimeImmutable
    {
        return self::tryParseDateTime($value) ?? throw new \InvalidArgumentException(sprintf('"%s" is not an RFC 3339 point in time.', $value));
    }

    private static function appTimeZone(): DateTimeZone
    {
        return new DateTimeZone(date_default_timezone_get());
    }
}
