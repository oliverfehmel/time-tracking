<?php

namespace App\Tests\Service;

use App\Service\UserTimeZone;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;

final class UserTimeZoneTest extends DatabaseTestCase
{
    use AppTimeZone;

    public function testPersonalZoneOrTheDefault(): void
    {
        $zones = $this->service(UserTimeZone::class);
        $user  = $this->factory->user();

        self::assertSame('UTC', $zones->defaultZone(), 'APP_TIMEZONE of the test suite');
        self::assertSame('UTC', $zones->zoneOf($user));
        self::assertSame('UTC', $zones->zoneOf(null));

        $user->setTimeZone('America/New_York');
        self::assertSame('America/New_York', $zones->zoneOf($user));

        // An identifier that no longer exists (or was written around the validation) falls back to the default
        $user->setTimeZone('Mars/Olympus_Mons');
        self::assertSame('UTC', $zones->zoneOf($user));
    }

    public function testApplySwitchesTheAppTimeZone(): void
    {
        $zones = $this->service(UserTimeZone::class);
        $user  = $this->factory->user();
        $user->setTimeZone('Asia/Tokyo');

        try {
            $zones->apply($user);
            self::assertSame('Asia/Tokyo', date_default_timezone_get());
        } finally {
            $zones->apply(null);
        }
        self::assertSame('UTC', date_default_timezone_get());
    }

    public function testLegacyAliasesStayInEffect(): void
    {
        $user = $this->factory->user();
        $alias = self::legacyZoneAlias();
        $user->setTimeZone($alias);

        self::assertSame($alias, $this->service(UserTimeZone::class)->zoneOf($user));
    }
}
