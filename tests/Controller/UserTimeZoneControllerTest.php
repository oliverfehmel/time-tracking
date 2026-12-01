<?php

namespace App\Tests\Controller;

use App\Tests\Support\FunctionalTestCase;

/**
 * Choosing a personal time zone in the profile and the user administration, and the admin year report in the user's
 * zone. The suite's default zone is UTC.
 */
final class UserTimeZoneControllerTest extends FunctionalTestCase
{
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
}
