<?php

namespace App\Tests\Controller;

use App\Tests\Support\FunctionalTestCase;

final class AdminTimeTrackingControllerTest extends FunctionalTestCase
{
    public function testUsersPageListsAllUsersWithLinkToTheirYear(): void
    {
        self::mockTime('2030-06-15 12:00:00');
        $user = $this->factory->user(name: 'Tracked Person');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Tracked Person');
        self::assertCount(1, $crawler->filter(sprintf('a[href^="/admin/time-tracking/%d/"]', $user->getId())));
    }

    public function testUsersPageShowsEachUsersBalanceOverTheirOwnDays(): void
    {
        // Tue 1 Jan 2030 12:00 UTC is already Wed 2 Jan 02:00 in Kiritimati (UTC+14): two workdays of Soll there
        self::mockTime('2030-01-01 12:00:00');
        $utc = $this->factory->user(name: 'Anna Utc');
        $this->factory->timeEntry($utc, '2030-01-01 08:00', '2030-01-01 11:00');
        $east = $this->factory->user(name: 'Bert East');
        $east->setTimeZone('Pacific/Kiritimati');
        $this->factory->save($east);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking');

        self::assertResponseIsSuccessful();
        $balance = static fn(string $name) => trim($crawler->filter('tbody tr')->reduce(static fn($tr) => str_contains($tr->text(), $name))->filter('td')->eq(2)->text());
        self::assertSame('-5:00', $balance('Anna Utc'));
        self::assertSame('-16:00', $balance('Bert East'));
        self::assertSelectorTextContains('thead', 'Saldo dieses Jahr');
    }

    public function testUsersPageIsRenderedInTheAdminsZoneAfterTheBalances(): void
    {
        // 31 Dec 2030 12:00 UTC is already 1 Jan 2031 in Kiritimati — the zone of the last user in the list
        self::mockTime('2030-12-31 12:00:00');
        $east = $this->factory->user(name: 'Zora East');
        $east->setTimeZone('Pacific/Kiritimati');
        $this->factory->save($east);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter(sprintf('a[href="/admin/time-tracking/%d/2030"]', $east->getId())));
    }

    public function testUsersPageWithCarryOver(): void
    {
        self::mockTime('2030-01-01 12:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user(name: 'Carla Carry');
        $user->setBalanceStartDate(new \DateTimeImmutable('2029-12-31'));
        $user->setOpeningBalanceMinutes(600);
        $this->factory->save($user);
        $later = $this->factory->user(name: 'Dora Later');
        $later->setBalanceStartDate(new \DateTimeImmutable('2031-01-01'));
        $this->factory->save($later);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking');

        $balance = static fn(string $name) => trim($crawler->filter('tbody tr')->reduce(static fn($tr) => str_contains($tr->text(), $name))->filter('td')->eq(2)->text());
        // +10 h opening, Soll 31 Dec + 1 Jan = 16 h
        self::assertSame('-6:00', $balance('Carla Carry'));
        self::assertSame('—', $balance('Dora Later'));
        self::assertSelectorTextContains('thead', 'Überstundensaldo');
    }

    public function testYearViewShowsTheUsersYearSummaryInTheirZone(): void
    {
        self::mockTime('2030-01-01 12:00:00');
        $user = $this->factory->user();
        $user->setTimeZone('Pacific/Kiritimati');
        $this->factory->save($user);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking/' . $user->getId() . '/2030');

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['0:00', '16:00', '-16:00'],
            $crawler->filter('section[aria-labelledby="tt-year-summary-2030"] .tt-kpi-value')->each(static fn($v) => trim($v->text())),
        );
        self::assertSame('-16:00', trim($crawler->filter('details.tt-month summary .tt-kpi-value')->eq(3)->text()));
    }

    public function testYearViewShowsTheUsersTimes(): void
    {
        self::mockTime('2030-06-15 12:00:00');
        $user = $this->factory->user(name: 'Tracked Person');
        $this->factory->timeEntry($user, '2030-06-03 08:00:00', '2030-06-03 12:30:00');
        $this->factory->timeEntry($this->factory->user(), '2030-06-04 08:00:00', '2030-06-04 09:00:00');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking/' . $user->getId() . '/2030');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1 + p', 'Tracked Person');
        $row = static fn(string $day) => $crawler->filter('tr.tt-day')->reduce(static fn($tr) => str_contains($tr->text(), $day))->text();
        self::assertStringContainsString('08:00', $row('03.06.2030'));
        self::assertStringContainsString('12:30', $row('03.06.2030'));
        self::assertStringContainsString('4:30', $row('03.06.2030'));
        // The other user's entry is not part of this report
        self::assertStringNotContainsString('09:00', $row('04.06.2030'));
    }

    public function testYearNavigationAroundTheCurrentYear(): void
    {
        self::mockTime('2030-06-15 12:00:00');
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());
        $year = 2030;

        $crawler = $this->client->request('GET', sprintf('/admin/time-tracking/%d/%d', $user->getId(), $year - 1));

        self::assertResponseIsSuccessful();
        $links = $crawler->filter(sprintf('a[href^="/admin/time-tracking/%d/"]', $user->getId()));
        self::assertSame(
            array_map('strval', range($year - 2, $year + 1)),
            $links->each(static fn($a) => trim($a->text())),
        );
        self::assertSame((string) ($year - 1), trim($links->filter('.btn-dark')->text()));
    }

    public function testUnknownUserIsNotFound(): void
    {
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/time-tracking/999999999/2030');

        self::assertResponseStatusCodeSame(404);
    }
}
