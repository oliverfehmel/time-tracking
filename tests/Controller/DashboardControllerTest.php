<?php

namespace App\Tests\Controller;

use App\Entity\AbsenceRequest;
use App\Entity\TimeEntry;
use App\Entity\WorkLocation;
use App\Repository\TimeEntryRepository;
use App\Tests\Support\FunctionalTestCase;
use DateTimeImmutable;

/**
 * Characterisation tests for the dashboard actions (timer, today's work location).
 */
final class DashboardControllerTest extends FunctionalTestCase
{
    public function testStartCreatesRunningEntry(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $token = $this->csrfTokenFor('/', '/time/start');
        $this->client->request('POST', '/time/start', ['_token' => $token]);

        self::assertResponseRedirects('/');
        $this->assertFlash('success', 'flash.timer_started');
        self::assertNotNull(static::getContainer()->get(TimeEntryRepository::class)->findRunningForUser($user));
    }

    public function testStartWhileRunningIsRejected(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);
        // Render the start form first, then start a timer behind the page's back.
        $token = $this->csrfTokenFor('/', '/time/start');
        $this->factory->timeEntry($user, '-1 hour', null);

        $this->client->request('POST', '/time/start', ['_token' => $token]);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.timer_already_running');
        self::assertCount(1, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testStopFinishesRunningEntry(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, '-1 hour', null);
        $this->loginAs($user);

        $token = $this->csrfTokenFor('/', '/time/stop');
        $this->client->request('POST', '/time/stop', ['_token' => $token]);

        self::assertResponseRedirects('/');
        $this->assertFlash('success', 'flash.timer_stopped');
        self::assertNotNull($this->reload($entry)->getStoppedAt());
    }

    public function testStopWithoutRunningTimer(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, '-1 hour', null);
        $this->loginAs($user);
        $token = $this->csrfTokenFor('/', '/time/stop');
        $entry->setStoppedAt(new DateTimeImmutable());
        $this->em->flush();

        $this->client->request('POST', '/time/stop', ['_token' => $token]);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.no_running_timer');
    }

    public function testInvalidCsrfTokenIsRejected(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $this->client->request('POST', '/time/start', ['_token' => 'invalid']);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNull(static::getContainer()->get(TimeEntryRepository::class)->findRunningForUser($user));
    }

    public function testDashboardShowsTheMonthBalanceAndTheBalanceOfTheYear(): void
    {
        // Fri 4 Jan 2030: Soll 1–4 Jan = 32 h, worked 10 h; the 9 h of Mon 31 Dec 2029 (Soll 8 h) belong to last year
        self::mockTime('2030-01-04 18:00:00');
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2029-12-31 08:00', '2029-12-31 17:00');
        $this->factory->timeEntry($user, '2030-01-02 08:00', '2030-01-02 18:00');
        $this->loginAs($user);

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextSame('#tt-dashboard-month-balance', 'Saldo Monat: -22:00');
        self::assertSelectorTextSame('#tt-dashboard-balance', '-22:00');
        self::assertSelectorTextContains('body', 'Saldo dieses Jahr');
    }

    public function testDashboardBalanceIncludesTheCarryOver(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2029-12-31 08:00', '2029-12-31 17:00');
        $this->factory->timeEntry($user, '2030-01-02 08:00', '2030-01-02 18:00');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/');

        self::assertSelectorTextSame('#tt-dashboard-month-balance', 'Saldo Monat: -22:00');
        self::assertSelectorTextSame('#tt-dashboard-balance', '-21:00');
        self::assertSelectorTextContains('body', 'Überstundensaldo');
        self::assertCount(1, $crawler->filter('a[href="/time-tracking/2030"]'));
    }

    public function testDashboardBalanceBeforeTheBalanceStarts(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $this->factory->settings(['overtimeCarryOver' => true]);
        $user = $this->factory->user();
        $user->setBalanceStartDate(new DateTimeImmutable('2031-01-01'));
        $this->factory->save($user);
        $this->loginAs($user);

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#tt-dashboard-balance', '—');
    }

    public function testANewHireHasNoTargetTimeBeforeTheirBalanceStart(): void
    {
        // Fri 14 June 2030, first working day Mon 10 June: Soll 40 h since then, worked 9 h
        self::mockTime('2030-06-14 18:00:00');
        $user = $this->factory->user();
        $user->setBalanceStartDate(new DateTimeImmutable('2030-06-10'));
        $this->factory->save($user);
        $this->factory->timeEntry($user, '2030-06-10 08:00', '2030-06-10 17:00');
        $this->loginAs($user);

        $this->client->request('GET', '/');

        self::assertSelectorTextSame('#tt-dashboard-month-balance', 'Saldo Monat: -31:00');
        self::assertSelectorTextSame('#tt-dashboard-balance', '-31:00');
    }

    public function testDashboardOffersStartOrStopDependingOnTheTimer(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('form[action="/time/start"]'));
        self::assertCount(0, $crawler->filter('form[action="/time/stop"]'));

        $this->factory->timeEntry($user, '-1 hour', null);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('form[action="/time/start"]'));
        self::assertCount(1, $crawler->filter('form[action="/time/stop"]'));
    }

    public function testTheRunningTimerLinksToItsEditFormWhileEditingIsAllowed(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('a[href*="/time-tracking/entry/"]'), 'no timer, no link');

        $timer = $this->factory->timeEntry($user, '-1 hour', null);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(1, $crawler->filter('a[href="/time-tracking/entry/' . $timer->getId() . '/edit"]'));

        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('a[href*="/time-tracking/entry/"]'));
    }

    public function testTheRunningTimerHasNoEditLinkInALockedMonth(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2030-06-03 08:00:00', null);
        $this->loginAs($user);
        self::mockTime('2030-09-15 12:00:00');

        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('a[href*="/time-tracking/entry/"]'));
    }

    public function testDashboardCountsLiveOnlyWhileTheTimerRuns(): void
    {
        self::mockTime('2030-01-04 18:00:00');
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/');
        self::assertCount(0, $crawler->filter('[data-controller="live-timer"]'));
        self::assertCount(0, $crawler->filter('[data-live-timer-target]'));
        self::assertCount(1, $crawler->filter('meta[name="turbo-cache-control"][content="no-cache"]'));

        // 2 h today so far; Soll 1–4 Jan = 32 h
        $entry   = $this->factory->timeEntry($user, '2030-01-04 16:00', null);
        $crawler = $this->client->request('GET', '/');

        $live = $crawler->filter('[data-controller="live-timer"]');
        self::assertCount(1, $live);
        self::assertSame((string) $entry->getId(), $live->attr('data-live-timer-entry-id-value'));
        self::assertSame('1893772800000', $live->attr('data-live-timer-started-at-value')); // 2030-01-04 16:00 UTC
        self::assertSame('7200', $live->attr('data-live-timer-today-raw-value'));
        self::assertSame('/time/running', $live->attr('data-live-timer-status-url-value'));
        self::assertSame('1893801600000', $live->attr('data-live-timer-day-ends-at-value')); // 2030-01-05 00:00 UTC

        self::assertSame('[{"afterSeconds":32400,"pauseMinutes":0},{"afterSeconds":21600,"pauseMinutes":0}]', $live->attr('data-live-timer-break-rule-value'));

        // Each figure without today's 2 h; the balances are signed
        self::assertCount(5, $crawler->filter('[data-live-timer-target="figure"]'));
        foreach ([
            '#tt-dashboard-today'                           => '0',
            '#tt-dashboard-week'                            => '0',
            '#tt-dashboard-month'                           => '0',
            '#tt-dashboard-month-balance [data-live-signed]' => '-115200',
            '#tt-dashboard-balance[data-live-signed]'        => '-115200',
        ] as $selector => $base) {
            $figure = $crawler->filter($selector);
            self::assertSame('figure', $figure->attr('data-live-timer-target'), $selector);
            self::assertSame($base, $figure->attr('data-live-base'), $selector);
        }
    }

    public function testTheLiveDayEndsAtTheUsersLocalMidnight(): void
    {
        // 15:00 UTC is 03:00 on 13 June in Auckland (UTC+12): the day ends at 12:00 UTC on 13 June
        self::mockTime('2030-06-12 15:00:00');
        $user = $this->factory->user();
        $user->setTimeZone('Pacific/Auckland');
        $this->factory->save($user);
        $this->factory->timeEntry($user, '2030-06-12 14:00', null);
        $this->loginAs($user);

        $live = $this->client->request('GET', '/')->filter('[data-controller="live-timer"]');

        self::assertSame((string) (new DateTimeImmutable('2030-06-13 12:00')->getTimestamp() * 1000), $live->attr('data-live-timer-day-ends-at-value'));
        self::assertSame('3600', $live->attr('data-live-timer-today-raw-value'));
    }

    public function testRunningTimerStatus(): void
    {
        $user  = $this->factory->user();
        $other = $this->factory->user();
        $this->factory->timeEntry($other, '-1 hour', null);
        $this->loginAs($user);

        $this->client->request('GET', '/time/running');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Content-Type', 'application/json');
        self::assertStringContainsString('no-store', (string) $this->client->getResponse()->headers->get('Cache-Control'));
        $status = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertSame(['entryId', 'now', 'todayRawSeconds', 'breakRule'], array_keys($status));
        self::assertNull($status['entryId']);
        self::assertSame(0, $status['todayRawSeconds']);

        $entry = $this->factory->timeEntry($user, '-1 hour', null);
        $this->client->request('GET', '/time/running');
        self::assertSame($entry->getId(), json_decode((string) $this->client->getResponse()->getContent(), true)['entryId']);
    }

    public function testRunningTimerStatusRequiresLogin(): void
    {
        $this->client->request('GET', '/time/running');

        self::assertResponseRedirects('/login');
    }

    public function testTheLiveStatusPollIsNotTheTargetAfterLogin(): void
    {
        // The dashboard polls as XMLHttpRequest: logged out in the meantime, logging in must still lead to the dashboard
        $this->client->request('GET', '/time/running', server: ['HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest']);

        self::assertResponseRedirects('/login');
        self::assertNull($this->client->getRequest()->getSession()->get('_security.main.target_path'));

        // A plain page request is remembered
        $this->client->request('GET', '/time/running');
        self::assertStringEndsWith('/time/running', (string) $this->client->getRequest()->getSession()->get('_security.main.target_path'));
    }

    public function testTimerActionsRequirePost(): void
    {
        $this->loginAs($this->factory->user());

        foreach (['/time/start', '/time/stop', '/time/work-location'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(405, $path);
        }
    }

    public function testStopWithInvalidCsrfTokenKeepsTimerRunning(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '-1 hour', null);
        $this->loginAs($user);

        $this->client->request('POST', '/time/stop', ['_token' => 'invalid']);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNotNull(static::getContainer()->get(TimeEntryRepository::class)->findRunningForUser($user));
    }

    public function testSetTodayWorkLocationWithInvalidCsrfTokenIsRejected(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->workLocationType();
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => true]);
        $this->loginAs($user);

        $this->client->request('POST', '/time/work-location', ['_token' => 'invalid', 'location_type_id' => $type->getId()]);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }

    public function testCurrentAbsenceShowsWhetherItIsStillPending(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType();
        $today = new DateTimeImmutable('today')->format('Y-m-d');
        $this->factory->absenceRequest($user, $type, $today);
        $this->loginAs($user);

        $this->client->request('GET', '/');
        self::assertSelectorExists('[data-testid="current-absence"]');
        self::assertSelectorExists('[data-testid="current-absence-pending"]');

        $this->em->getRepository(AbsenceRequest::class)->findOneBy(['requestedBy' => $user])->setStatus(AbsenceRequest::STATUS_APPROVED);
        $this->em->flush();
        $this->client->request('GET', '/');
        self::assertSelectorExists('[data-testid="current-absence"]');
        self::assertSelectorNotExists('[data-testid="current-absence-pending"]');
        self::assertSelectorExists('[data-testid="current-absence-approved"]');
    }

    public function testSetTodayWorkLocation(): void
    {
        $user   = $this->factory->user();
        $office = $this->factory->workLocationType(default: true);
        $home   = $this->factory->workLocationType();
        $this->loginAs($user);

        $token = $this->csrfTokenFor('/', '/time/work-location');
        $this->client->request('POST', '/time/work-location', ['_token' => $token, 'location_type_id' => $home->getId()]);

        self::assertResponseRedirects('/');
        $this->assertFlash('success', 'flash.work_location_saved');
        $location = $this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user, 'date' => new DateTimeImmutable('today')]);
        self::assertSame($home->getId(), $location?->getLocationType()->getId());
        self::assertNotSame($office->getId(), $location->getLocationType()->getId());
    }

    public function testSetTodayWorkLocationRejectsInactiveType(): void
    {
        $user     = $this->factory->user();
        $this->factory->workLocationType(default: true);
        $inactive = $this->factory->workLocationType(active: false);
        $this->loginAs($user);

        $token = $this->csrfTokenFor('/', '/time/work-location');
        $this->client->request('POST', '/time/work-location', ['_token' => $token, 'location_type_id' => $inactive->getId()]);

        self::assertResponseRedirects('/');
        $this->assertFlash('error', 'flash.work_location_invalid');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }

    public function testSetTodayWorkLocationIsBlockedWhenEditingIsDisabled(): void
    {
        $user = $this->factory->user();
        $home = $this->factory->workLocationType(default: true);
        $this->loginAs($user);
        $token = $this->csrfTokenFor('/', '/time/work-location');
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);

        $this->client->request('POST', '/time/work-location', ['_token' => $token, 'location_type_id' => $home->getId()]);

        self::assertResponseRedirects('/');
        self::assertNull($this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]));
    }
}
