<?php

namespace App\Tests\Controller;

use App\Tests\Support\AppTimeZone;
use App\Tests\Support\FunctionalTestCase;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Choosing a personal time zone in the profile and the user administration, and the admin year report in the user's
 * zone. The suite's default zone is UTC.
 */
final class UserTimeZoneControllerTest extends FunctionalTestCase
{
    use AppTimeZone;

    public function testProfileOffersTheDefaultAndAListOfZones(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
        self::assertSame('Standard (UTC)', trim($crawler->filter('select[name="profile[timeZone]"] option')->first()->text()));
        self::assertCount(1, $crawler->filter('select[name="profile[timeZone]"] option[value="America/New_York"]'));

        $form = $crawler->filter('form[name="profile"]')->form();
        $form['profile[timeZone]'] = 'America/New_York';
        $this->client->submit($form);
        self::assertResponseRedirects('/profile');
        self::assertSame('America/New_York', $this->reload($user)->getTimeZone());

        $form = $this->client->request('GET', '/profile')->filter('form[name="profile"]')->form();
        $form['profile[timeZone]'] = '';
        $this->client->submit($form);
        self::assertNull($this->reload($user)->getTimeZone(), 'back to the default');
    }

    public function testAdminSetsTheZoneOfAUser(): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $form    = $crawler->filter('form')->reduce(fn($f) => $f->filter('select[name$="[timeZone]"]')->count() > 0)->form();
        $field   = $crawler->filter('select[name$="[timeZone]"]')->attr('name');
        $form[$field] = 'Asia/Tokyo';
        $this->client->submit($form);

        self::assertSame('Asia/Tokyo', $this->reload($user)->getTimeZone());
    }

    public function testAdminYearReportNamesTheUsersZone(): void
    {
        $user = $this->factory->user();
        $user->setTimeZone('Asia/Tokyo');
        $this->em->flush();
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/time-tracking/' . $user->getId() . '/' . date('Y'));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Asia/Tokyo');
    }

    public function testPagesShowAndTakeTheUsersLocalTimes(): void
    {
        self::mockTime(new DateTimeImmutable('2026-11-05 18:00:00', new DateTimeZone('UTC')));
        $user = $this->factory->user();
        $user->setTimeZone('America/New_York'); // UTC-5 in November
        $this->factory->timeEntry($user, '2026-11-05 14:00', '2026-11-05 15:00');
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/day/2026-11-05');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '09:00');
        self::assertSelectorTextContains('body', '10:00');

        $form = $this->client->request('GET', '/time-tracking/entry/new/2026-11-05')->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '2026-11-05T11:00';
        $form['time_entry[endTime]']   = '2026-11-05T12:00';
        $this->client->submit($form);

        self::assertSame(
            ['2026-11-05 14:00:00', '2026-11-05 16:00:00'],
            $this->em->getConnection()->fetchFirstColumn('SELECT started_at FROM time_entry WHERE user_id = ? ORDER BY started_at', [$user->getId()]),
        );
    }

    public function testAdminYearReportListsTheUsersLocalDays(): void
    {
        $user = $this->factory->user();
        $user->setTimeZone('Asia/Tokyo');
        // 16:30–17:30 UTC on the 5th is 01:30–02:30 on the 6th in Tokyo
        $this->factory->timeEntry($user, '2026-11-05 16:30', '2026-11-05 17:30');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/time-tracking/' . $user->getId() . '/2026');

        self::assertResponseIsSuccessful();
        $row = $crawler->filter('tr')->reduce(fn($tr) => str_contains($tr->text(), '06.11.2026'));
        self::assertCount(1, $row);
        self::assertStringContainsString('01:30', $row->text());
        self::assertStringContainsString('02:30', $row->text());
    }

    public function testImpersonationWorksInTheImpersonatedUsersZone(): void
    {
        $user = $this->factory->user();
        $user->setTimeZone('America/New_York');
        $this->factory->timeEntry($user, '2026-11-05 14:00', '2026-11-05 15:00'); // 09:00–10:00 in New York
        $admin = $this->factory->admin();
        $admin->setTimeZone('Asia/Tokyo');
        $this->em->flush();
        $this->loginAs($admin);

        $this->client->request('GET', '/?_switch_user=' . urlencode((string) $user->getEmail()));
        $this->client->request('GET', '/time-tracking/day/2026-11-05');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', '09:00');
    }

    public function testALegacyZoneNameIsKeptAndOffered(): void
    {
        $user = $this->factory->user();
        $alias = self::legacyZoneAlias(); // e.g. Europe/Kiev, an alias of Europe/Kyiv since tzdata 2022b
        $user->setTimeZone($alias);
        $this->em->flush();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        self::assertCount(1, $crawler->filter('select[name="profile[timeZone]"] option[value="' . $alias . '"][selected]'));

        $this->client->submit($crawler->filter('form[name="profile"]')->form());
        self::assertResponseRedirects('/profile');
        self::assertSame($alias, $this->reload($user)->getTimeZone(), 'saving the profile keeps it');
    }
}
