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
