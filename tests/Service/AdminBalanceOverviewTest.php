<?php

namespace App\Tests\Service;

use App\Service\AdminBalanceOverview;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * The balances of the admin user list, each over the user's own local days. Users work 8 h a day, no break deductions.
 */
final class AdminBalanceOverviewTest extends DatabaseTestCase
{
    private const int HOUR = 3600;

    public function testEachBalanceCountsTheUsersOwnDays(): void
    {
        // Tue 1 Jan 2030 12:00 UTC is already Wed 2 Jan 02:00 in Kiritimati (UTC+14): two workdays of Soll there
        self::mockTime('2030-01-01 12:00:00');
        $utc = $this->factory->user();
        $this->factory->timeEntry($utc, '2030-01-01 08:00', '2030-01-01 11:00');
        $east = $this->factory->user();
        $east->setTimeZone('Pacific/Kiritimati');
        $west = $this->factory->user();
        $west->setTimeZone('Pacific/Pago_Pago');
        $this->factory->save($east);
        $this->factory->save($west);

        $balances = $this->service(AdminBalanceOverview::class)->currentBalances([$utc, $east, $west], $this->factory->settings());

        self::assertSame([
            $utc->getId()  => 3 * self::HOUR - 8 * self::HOUR,
            $east->getId() => -16 * self::HOUR,
            // Still Tue 1 Jan 01:00 in Pago Pago (UTC−11): one workday
            $west->getId() => -8 * self::HOUR,
        ], $balances);
    }

    public function testTheZoneOfTheCallerIsRestored(): void
    {
        self::mockTime('2030-01-01 12:00:00');
        $east = $this->factory->user();
        $east->setTimeZone('Pacific/Kiritimati');
        $this->factory->save($east);

        try {
            date_default_timezone_set('America/New_York');
            $this->service(AdminBalanceOverview::class)->currentBalances([$east], $this->factory->settings());
            self::assertSame('America/New_York', date_default_timezone_get());
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function testABalanceThatStartsAfterThisYearIsNull(): void
    {
        self::mockTime('2030-06-14 18:00:00');
        $later = $this->factory->user();
        $later->setBalanceStartDate(new DateTimeImmutable('2031-01-01'));
        $this->factory->save($later);

        foreach ([false, true] as $carryOver) {
            $settings = $this->factory->settings(['overtimeCarryOver' => $carryOver]);
            self::assertSame([$later->getId() => null], $this->service(AdminBalanceOverview::class)->currentBalances([$later], $settings));
        }
    }

    public function testNoUsersNoBalances(): void
    {
        self::assertSame([], $this->service(AdminBalanceOverview::class)->currentBalances([], $this->factory->settings()));
    }
}
