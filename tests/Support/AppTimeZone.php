<?php

namespace App\Tests\Support;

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

    #[After]
    protected function restoreAppTimeZone(): void
    {
        if (self::$suiteTimeZone !== null) {
            $_SERVER['APP_TIMEZONE'] = $_ENV['APP_TIMEZONE'] = self::$suiteTimeZone;
            date_default_timezone_set(self::$suiteTimeZone);
        }
    }
}
