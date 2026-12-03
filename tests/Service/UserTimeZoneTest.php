<?php

namespace App\Tests\Service;

use App\Service\UserTimeZone;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use Twig\Environment;
use Twig\Extension\CoreExtension;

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

    public function testRunAsSwitchesBackToThePreviousZone(): void
    {
        $zones = $this->service(UserTimeZone::class);
        $twig  = $this->service(Environment::class)->getExtension(CoreExtension::class);
        $user  = $this->factory->user();
        $user->setTimeZone('Asia/Tokyo');

        try {
            // The zone before is not the default one: it is restored, not reset
            date_default_timezone_set('America/New_York');
            $twig->setTimezone('America/New_York');

            self::assertSame('Asia/Tokyo', $zones->runAs($user, static fn (): string => date_default_timezone_get()));
            self::assertSame('America/New_York', date_default_timezone_get());
            self::assertSame('America/New_York', $twig->getTimezone()->getName());

            try {
                $zones->runAs($user, static fn () => throw new \RuntimeException('failed'));
                self::fail('The exception is passed on');
            } catch (\RuntimeException) {
            }
            self::assertSame('America/New_York', date_default_timezone_get());
            self::assertSame('America/New_York', $twig->getTimezone()->getName());
        } finally {
            $zones->apply(null);
        }
    }

    public function testLegacyAliasesStayInEffect(): void
    {
        $user = $this->factory->user();
        $alias = self::legacyZoneAlias();
        $user->setTimeZone($alias);

        self::assertSame($alias, $this->service(UserTimeZone::class)->zoneOf($user));
    }
}
