<?php

namespace App\Doctrine;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\DateTimeImmutableType;
use Doctrine\DBAL\Types\Exception\InvalidFormat;

/**
 * Replaces Doctrine's `datetime_immutable`: points in time are stored in UTC, whatever time zone the PHP value carries,
 * and are read back in the app time zone (the PHP default, see APP_TIMEZONE).
 *
 * The app computes and displays in the organisation's time zone, but DATETIME columns have no zone of their own — the
 * stock type writes the wall time of whatever object it gets. Converting here keeps stored values unambiguous (no
 * daylight saving gaps or repeats) and lets services pass values in any zone. Existing data was written by PHP running
 * in UTC, so it stays valid.
 *
 * DATE columns (`date_immutable`) are calendar days and stay as they are. Query parameters compared with them must
 * therefore be typed explicitly as `Types::DATE_IMMUTABLE` — an untyped DateTimeImmutable parameter is inferred as
 * `datetime_immutable` and would be shifted to UTC (local midnight becomes the previous evening).
 */
final class UtcDateTimeImmutableType extends DateTimeImmutableType
{
    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if ($value instanceof DateTimeImmutable) {
            $value = $value->setTimezone(self::utc());
        }

        return parent::convertToDatabaseValue($value, $platform);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if ($value === null || $value instanceof DateTimeImmutable) {
            return $value;
        }

        $dateTime = DateTimeImmutable::createFromFormat($platform->getDateTimeFormatString(), $value, self::utc());
        if ($dateTime === false) {
            try {
                $dateTime = new DateTimeImmutable($value, self::utc());
            } catch (\Exception $e) {
                throw InvalidFormat::new($value, static::class, $platform->getDateTimeFormatString(), $e);
            }
        }

        return $dateTime->setTimezone(new DateTimeZone(date_default_timezone_get()));
    }

    private static function utc(): DateTimeZone
    {
        return new DateTimeZone('UTC');
    }
}
