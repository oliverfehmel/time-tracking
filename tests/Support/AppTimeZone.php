<?php

namespace App\Tests\Support;

use App\Service\UserTimeZone;
use DateTimeZone;
use PHPUnit\Framework\Attributes\After;

/**
 * Runs a test in another app time zone (APP_TIMEZONE) than the suite's UTC. Call {@see useAppTimeZone()} before the
 * kernel boots (before parent::setUp() / createClient()); kernels booted later — also the reboot before every request —
 * pick it up. Pass mockTime() a DateTimeImmutable: a string is resolved against the UTC clock saved before the test.
 * Restored after the test.
 */
trait AppTimeZone
{
    private static ?string $suiteTimeZone = null;

    protected static function useAppTimeZone(string $zone): void
    {
        self::$suiteTimeZone ??= $_SERVER['APP_TIMEZONE'] ?? $_ENV['APP_TIMEZONE'] ?? date_default_timezone_get();
        $_SERVER['APP_TIMEZONE'] = $_ENV['APP_TIMEZONE'] = $zone;
        date_default_timezone_set($zone);
    }

    /**
     * A legacy alias (e.g. Europe/Kiev) that this PHP knows but no longer lists. Which aliases exist depends on the
     * tzdata in use — Debian/Ubuntu ship them only with the tzdata-legacy package — so the test is skipped if none.
     */
    protected static function legacyZoneAlias(): string
    {
        foreach (['Europe/Kiev', 'Asia/Calcutta', 'Asia/Saigon', 'US/Eastern', 'Europe/Belfast'] as $zone) {
            if (UserTimeZone::isIdentifier($zone) && !in_array($zone, DateTimeZone::listIdentifiers(), true)) {
                return $zone;
            }
        }

        self::markTestSkipped('This PHP knows no legacy time zone aliases (on Debian/Ubuntu they come with tzdata-legacy).');
    }

    #[After]
    protected function restoreAppTimeZone(): void
    {
        if (self::$suiteTimeZone !== null) {
            $_SERVER['APP_TIMEZONE'] = $_ENV['APP_TIMEZONE'] = self::$suiteTimeZone;
            date_default_timezone_set(self::$suiteTimeZone);
        }
    }
}
