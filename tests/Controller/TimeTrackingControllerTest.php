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

    public function testYearViewShowsTheYearTotalAndTheRunningBalancePerMonth(): void
    {
        // Fri 4 Jan 2030: Soll 1–4 Jan = 32 h, worked 10 h
        self::mockTime('2030-01-04 18:00:00');
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2029-12-31 08:00', '2029-12-31 17:00'); // last year: not carried over
        $this->factory->timeEntry($user, '2030-01-02 08:00', '2030-01-02 18:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        self::assertResponseIsSuccessful();
        self::assertSame(['10:00', '32:00', '-22:00'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
        self::assertSame(['10:00', '32:00', '-22:00', '-22:00'], $this->kpis($crawler, '#tt-month-2030-1 summary'));
        // Later months add no Soll yet: the running balance stays
        self::assertSame(['0:00', '0:00', '+0:00', '-22:00'], $this->kpis($crawler, '#tt-month-2030-2 summary'));
    }

    public function testYearViewWithCarryOverShowsTheCarriedOverBalance(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2029-12-31 08:00', '2029-12-31 17:00'); // +1 h
        $this->factory->timeEntry($user, '2030-01-02 08:00', '2030-01-02 18:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        self::assertSame(['10:00', '32:00', '-22:00', '+1:00', '-21:00'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
        self::assertSame('-21:00', $this->kpis($crawler, '#tt-month-2030-1 summary')[3]);
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', 'Übertrag');
    }

    public function testYearViewOfABalanceStartingLater(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $user->setBalanceStartDate(new \DateTimeImmutable('2030-03-02'));
        $user->setOpeningBalanceMinutes(90);
        $this->factory->save($user);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        // The card counts from the balance start: nothing yet, so the balance is the opening balance
        self::assertSame(['0:00', '0:00', '+0:00', '+1:30', '+1:30'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', '02.03.2030');
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', 'Δ seit Beginn');
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', 'Anfangssaldo');
        self::assertSame('—', $this->kpis($crawler, '#tt-month-2030-1 summary')[3]);

        $crawler = $this->client->request('GET', '/time-tracking/2029');
        // The balance has not started yet: no figures, only the balance "—"
        self::assertSame(['—'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2029"]'));
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2029"]', 'erst nach diesem Jahr');
    }

    public function testYearSummaryOfABalanceStartingInTheYearAddsUp(): void
    {
        // Fri 14 June 2030: balance from Mon 10 June, Soll 40 h since then
        self::mockTime('2030-06-14 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $user->setBalanceStartDate(new \DateTimeImmutable('2030-06-10'));
        $user->setOpeningBalanceMinutes(120);
        $this->factory->save($user);
        $this->factory->timeEntry($user, '2030-06-07 08:00', '2030-06-07 18:00'); // before the start: not in the card
        $this->factory->timeEntry($user, '2030-06-10 08:00', '2030-06-10 18:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        // +2:00 opening + (10:00 − 40:00) = −28:00
        self::assertSame(['10:00', '40:00', '-30:00', '+2:00', '-28:00'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
    }

    public function testYearViewWithoutCarryOverStartsOnTheBalanceStartOfANewHire(): void
    {
        self::mockTime('2030-06-14 18:00:00');
        $user = $this->factory->user();
        $user->setBalanceStartDate(new \DateTimeImmutable('2030-06-10'));
        $user->setOpeningBalanceMinutes(120); // only used with carry-over
        $this->factory->save($user);
        $this->factory->timeEntry($user, '2030-06-10 08:00', '2030-06-10 18:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        self::assertSame(['10:00', '40:00', '-30:00'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', '10.06.2030');
        self::assertSame('—', $this->kpis($crawler, '#tt-month-2030-5 summary')[3]);
        // No target time before the first working day: May has none, June only from the 10th — month and balance agree
        self::assertSame(['0:00', '0:00', '+0:00', '—'], $this->kpis($crawler, '#tt-month-2030-5 summary'));
        self::assertSame(['10:00', '40:00', '-30:00', '-30:00'], $this->kpis($crawler, '#tt-month-2030-6 summary'));
    }

    public function testYearViewOfABalanceStartingOnTheFirstOfJanuaryShowsTheOpeningBalance(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $user->setBalanceStartDate(new \DateTimeImmutable('2030-01-01'));
        $user->setOpeningBalanceMinutes(600);
        $this->factory->save($user);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/2030');

        self::assertSame(['0:00', '32:00', '-32:00', '+10:00', '-22:00'], $this->kpis($crawler, 'section[aria-labelledby="tt-year-summary-2030"]'));
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', 'Anfangssaldo');
        self::assertSelectorTextContains('section[aria-labelledby="tt-year-summary-2030"]', '01.01.2030');
        self::assertSelectorTextNotContains('section[aria-labelledby="tt-year-summary-2030"]', 'Übertrag');
    }

    /**
     * @return list<string>
     */
    private function kpis(\Symfony\Component\DomCrawler\Crawler $crawler, string $selector): array
    {
        return $crawler->filter($selector)->first()->filter('.tt-kpi-value')->each(static fn($value) => trim($value->text()));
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
