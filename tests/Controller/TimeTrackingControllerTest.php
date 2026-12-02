<?php

namespace App\Tests\Controller;

use App\Tests\Support\FunctionalTestCase;
use Symfony\Contracts\Translation\TranslatorInterface;

final class TimeTrackingControllerTest extends FunctionalTestCase
{
    public function testYearViewShowsOwnTimesOnly(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2030-06-03 08:00:00', '2030-06-03 12:30:00');
        $this->factory->timeEntry($this->factory->user(), '2030-06-04 08:00:00', '2030-06-04 09:00:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        self::assertResponseIsSuccessful();
        $row = static fn(string $day) => $crawler->filter('tr')->reduce(static fn($tr) => str_contains($tr->text(), $day))->text();
        self::assertStringContainsString('4:30', $row('03.06.2030'));
        self::assertStringNotContainsString('09:00', $row('04.06.2030'));
    }

    public function testYearSwitcherAndOpenMonth(): void
    {
        self::mockTime('2030-06-15 12:00:00');
        $user = $this->factory->user();
        $this->loginAs($user);
        $year = 2030;

        $crawler = $this->client->request('GET', sprintf('/time-tracking/%d?month=3', $year));

        self::assertResponseIsSuccessful();
        $years = $crawler->filter('a[href^="/time-tracking/"]')
            ->reduce(static fn($a) => preg_match('#^/time-tracking/\d{4}$#', (string) $a->attr('href')) === 1 && preg_match('/^\d{4}$/', trim($a->text())) === 1)
            ->each(static fn($a) => trim($a->text()));
        self::assertSame(array_map('strval', range($year - 2, $year + 1)), $years);
        self::assertCount(1, $crawler->filter(sprintf('details#tt-month-%d-3[open]', $year)));
        self::assertCount(0, $crawler->filter(sprintf('details#tt-month-%d-4[open]', $year)));
    }

    public function testWorkLocationCsvCountsOwnWorkdaysPerLocation(): void
    {
        $user = $this->factory->user(email: 'csv.user@example.test');
        $this->em->createQuery('UPDATE App\Entity\WorkLocationType t SET t.isDefault = false')->execute();
        $office = $this->factory->workLocationType(default: true);
        $home   = $this->factory->workLocationType();
        // Two days at home, one in the office (default, no explicit record), one record without work
        foreach (['2030-06-03', '2030-06-04'] as $day) {
            $this->factory->timeEntry($user, "$day 08:00:00", "$day 16:00:00");
            $this->factory->workLocation($user, $day, $home);
        }
        $this->factory->timeEntry($user, '2030-06-05 08:00:00', '2030-06-05 16:00:00');
        $this->factory->workLocation($user, '2030-06-06', $home);
        // Another user's days do not count
        $other = $this->factory->user();
        $this->factory->timeEntry($other, '2030-06-03 08:00:00', '2030-06-03 16:00:00');
        $this->factory->workLocation($other, '2030-06-03', $office);
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/2030/work-locations.csv');

        self::assertResponseIsSuccessful();
        $response = $this->client->getResponse();
        self::assertStringStartsWith('text/csv', (string) $response->headers->get('Content-Type'));
        $translator = static::getContainer()->get(TranslatorInterface::class);
        self::assertSame(
            sprintf('attachment; filename=%s-csv_user_example_test-2030.csv', $translator->trans('time_tracking.csv.filename')),
            $response->headers->get('Content-Disposition'),
        );
        $lines = explode("\r\n", trim(substr((string) $response->getContent(), 3)));
        self::assertSame($translator->trans('time_tracking.csv.location') . ',' . $translator->trans('time_tracking.csv.days'), $lines[0]);
        self::assertSame([
            sprintf('%s,2', $home->getName()),
            sprintf('%s,1', $office->getName()),
        ], array_slice($lines, 1));
    }

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/time-tracking/2030/work-locations.csv');

        self::assertResponseRedirects('/login');
    }
}
