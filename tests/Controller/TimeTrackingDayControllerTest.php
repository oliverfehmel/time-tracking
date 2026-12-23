<?php

namespace App\Tests\Controller;

use App\Entity\TimeEntry;
use App\Entity\WorkLocation;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\FunctionalTestCase;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Characterisation tests for the day view: creating, editing and deleting time entries, setting the work location.
 */
final class TimeTrackingDayControllerTest extends FunctionalTestCase
{
    use AppTimeZone;

    private string $today;

    protected function setUp(): void
    {
        self::useAppTimeZone('Europe/Berlin');
        parent::setUp();
        $this->today = new DateTimeImmutable('today')->format('Y-m-d');
    }

    public function testCreateEntry(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/new/' . $this->today, '09:00', '12:30');

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('success', 'flash.time_entry_created');
        $entries = $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]);
        self::assertCount(1, $entries);
        self::assertSame($this->todayAt('09:00'), $entries[0]->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame($this->todayAt('12:30'), $entries[0]->getStoppedAt()->format('Y-m-d H:i'));
        self::assertSame(
            new DateTimeImmutable($this->todayAt('09:00'))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $this->storedValue($entries[0]),
        );
    }

    public function testEmptyStartIsAFieldErrorWithTranslatedLabels(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/' . $entry->getId() . '/edit');
        $form    = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '';
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Start', 'Ende'], $crawler->filter('form[name="time_entry"] label')->each(static fn($label) => trim($label->text())));
        self::assertSame($this->todayAt('08:00'), $this->reload($entry)->getStartedAt()->format('Y-m-d H:i'));
    }

    public function testFullyOverlappingEntryIsRejected(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('13:00'));
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/new/' . $this->today, '09:00', '12:00');

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('error', 'flash.time_range_fully_overlaps');
        self::assertCount(1, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testPartiallyOverlappingEntryIsAdjusted(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/new/' . $this->today, '09:00', '12:00');

        $this->assertFlash('warning', 'flash.time_range_adjusted');
        $new = $this->em->getRepository(TimeEntry::class)->findOneBy(['user' => $user], ['startedAt' => 'DESC']);
        self::assertSame($this->todayAt('10:00'), $new->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame($this->todayAt('12:00'), $new->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testEditOwnEntry(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/' . $entry->getId() . '/edit', '08:30', '11:00');

        $this->assertFlash('success', 'flash.time_entry_saved');
        $entry = $this->reload($entry);
        self::assertSame($this->todayAt('08:30'), $entry->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame($this->todayAt('11:00'), $entry->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testCreatingAnEntryRequiresAnEndTime(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/new/' . $this->today);
        self::assertCount(0, $crawler->filter('#time_entry_endTime_help'), 'no "leave empty" help outside a running timer');
        $crawler = $this->submitEntryForm('/time-tracking/entry/new/' . $this->today, '09:00', null);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib eine Endzeit an.', $crawler->filter('form[name="time_entry"]')->text());
        self::assertCount(0, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testClearingTheEndOfACompletedEntryIsAFieldError(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $crawler = $this->submitEntryForm('/time-tracking/entry/' . $entry->getId() . '/edit', '08:30', null);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Bitte gib eine Endzeit an.', $crawler->filter('form[name="time_entry"]')->text());
        $entry = $this->reload($entry);
        self::assertSame($this->todayAt('08:00'), $entry->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame($this->todayAt('10:00'), $entry->getStoppedAt()->format('Y-m-d H:i'));
    }

    public function testEditTheStartOfARunningTimerKeepsItRunning(): void
    {
        self::mockTime(new DateTimeImmutable($this->todayAt('12:00')));
        $user  = $this->factory->user();
        $timer = $this->factory->timeEntry($user, $this->todayAt('08:50'), null);
        // A meeting entered in advance inside the timer's period does not block the correction
        $this->factory->timeEntry($user, $this->todayAt('09:00'), $this->todayAt('09:30'));
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/' . $timer->getId() . '/edit');
        self::assertEmpty($crawler->filter('#time_entry_endTime')->attr('value'));
        self::assertNull($crawler->filter('#time_entry_endTime')->attr('required'));
        self::assertStringContainsString('Leer lassen, damit der Timer weiterläuft', $crawler->filter('#time_entry_endTime_help')->text());

        $this->submitEntryForm('/time-tracking/entry/' . $timer->getId() . '/edit', '08:10', null);

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('success', 'flash.time_entry_saved');
        $timer = $this->reload($timer);
        self::assertSame($this->todayAt('08:10'), $timer->getStartedAt()->format('Y-m-d H:i'));
        self::assertTrue($timer->isRunning());
    }

    public function testInvalidStartOfARunningTimerIsRefused(): void
    {
        self::mockTime(new DateTimeImmutable($this->todayAt('12:00')));
        $user  = $this->factory->user();
        $timer = $this->factory->timeEntry($user, $this->todayAt('08:50'), null);
        $this->factory->timeEntry($user, $this->todayAt('07:00'), $this->todayAt('08:00'));
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/' . $timer->getId() . '/edit', '07:30', null);
        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('error', 'flash.timer_start_overlaps');

        $this->submitEntryForm('/time-tracking/entry/' . $timer->getId() . '/edit', '12:30', null);
        $this->assertFlash('error', 'flash.time_in_future');

        $timer = $this->reload($timer);
        self::assertSame($this->todayAt('08:50'), $timer->getStartedAt()->format('Y-m-d H:i'));
        self::assertTrue($timer->isRunning());
    }

    public function testAnEndForARunningTimerStopsItAroundEntriesRecordedMeanwhile(): void
    {
        self::mockTime(new DateTimeImmutable($this->todayAt('12:00')));
        $user  = $this->factory->user();
        $timer = $this->factory->timeEntry($user, $this->todayAt('08:50'), null);
        $this->factory->timeEntry($user, $this->todayAt('09:00'), $this->todayAt('09:30'));
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/' . $timer->getId() . '/edit', '08:10', '11:15');

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('success', 'flash.timer_stopped');
        $this->assertFlash('warning', 'flash.time_range_adjusted');
        $this->em->clear();
        $entries = $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user], ['startedAt' => 'ASC']);
        self::assertSame(
            ['08:10-09:00', '09:00-09:30', '09:30-11:15'],
            array_map(static fn(TimeEntry $e) => $e->getStartedAt()->format('H:i') . '-' . $e->getStoppedAt()?->format('H:i'), $entries),
        );
    }

    public function testAnEndInTheFutureKeepsTheTimerRunning(): void
    {
        self::mockTime(new DateTimeImmutable($this->todayAt('12:00')));
        $user  = $this->factory->user();
        $timer = $this->factory->timeEntry($user, $this->todayAt('08:50'), null);
        $this->loginAs($user);

        $this->submitEntryForm('/time-tracking/entry/' . $timer->getId() . '/edit', '08:50', '13:00');

        $this->assertFlash('error', 'flash.time_in_future');
        self::assertTrue($this->reload($timer)->isRunning());
    }

    public function testEditForeignEntryIsForbidden(): void
    {
        $owner = $this->factory->user();
        $entry = $this->factory->timeEntry($owner, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/time-tracking/entry/' . $entry->getId() . '/edit');

        self::assertResponseStatusCodeSame(403);
    }

    public function testLockedMonthCannotBeEdited(): void
    {
        $user = $this->factory->user();
        $old  = new DateTimeImmutable('first day of this month')->modify('-3 months')->format('Y-m-d');
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/entry/new/' . $old);

        self::assertResponseRedirects('/time-tracking/day/' . $old);
        $this->assertFlash('error', 'flash.month_not_editable');
    }

    public function testDeleteOwnEntry(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $id    = $entry->getId();
        $this->loginAs($user);

        $token = $this->csrfTokenFor('/time-tracking/day/' . $this->today, '/time-tracking/entry/' . $id . '/delete');
        $this->client->request('POST', '/time-tracking/entry/' . $id . '/delete', ['_token' => $token]);

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('success', 'flash.time_entry_deleted');
        $this->em->clear();
        self::assertNull($this->em->find(TimeEntry::class, $id));
    }

    public function testDeleteForeignEntryIsForbidden(): void
    {
        $entry = $this->factory->timeEntry($this->factory->user(), $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($this->factory->user());

        $this->client->request('POST', '/time-tracking/entry/' . $entry->getId() . '/delete', ['_token' => 'x']);

        self::assertResponseStatusCodeSame(403);
        self::assertNotNull($this->reload($entry));
    }

    public function testDeleteWithInvalidCsrfTokenKeepsEntry(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $this->client->request('POST', '/time-tracking/entry/' . $entry->getId() . '/delete', ['_token' => 'invalid']);

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNotNull($this->reload($entry));
    }

    public function testDeleteRequiresPost(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('10:00'));
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/entry/' . $entry->getId() . '/delete');

        self::assertResponseStatusCodeSame(405);
        self::assertNotNull($this->reload($entry));
    }

    public function testEntryInLockedMonthCannotBeEditedOrDeleted(): void
    {
        $user  = $this->factory->user();
        $entry = $this->factory->timeEntry($user, '2030-06-03 08:00:00', '2030-06-03 10:00:00');
        $page  = '/time-tracking/day/2030-06-03';
        $this->loginAs($user);
        // The locked day page has no delete form; take the token while the month is still open
        self::mockTime('2030-06-15 12:00:00');
        $token = $this->csrfTokenFor($page, '/time-tracking/entry/' . $entry->getId() . '/delete');
        // Three months later June is locked
        self::mockTime('2030-09-15 12:00:00');

        $this->client->request('GET', '/time-tracking/entry/' . $entry->getId() . '/edit');
        self::assertResponseRedirects($page);
        $this->assertFlash('error', 'flash.month_not_editable');

        // Start the delete with an empty flash bag, so the assertion below cannot pass on the edit's message
        $this->client->getRequest()->getSession()->getFlashBag()->clear();
        $this->client->getRequest()->getSession()->save();

        $this->client->request('POST', '/time-tracking/entry/' . $entry->getId() . '/delete', ['_token' => $token]);
        self::assertResponseRedirects($page);
        $flashes = $this->client->getRequest()->getSession()->getFlashBag()->peek('error');
        self::assertSame(['flash.month_not_editable'], $flashes);
        self::assertNotNull($this->reload($entry));
    }

    public function testDayViewListsOnlyOwnEntries(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, $this->todayAt('08:00'), $this->todayAt('09:15'));
        $this->factory->timeEntry($this->factory->user(), $this->todayAt('13:00'), $this->todayAt('14:45'));
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/day/' . $this->today);

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('09:15', $body);
        self::assertStringNotContainsString('14:45', $body);
    }

    public function testDayViewEndsAtMidnightAlsoWhereSummerTimeStartsAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: that day starts at 01:00, the next one at 00:00 again
        $user = $this->factory->user();
        $user->setTimeZone('America/Santiago');
        $this->factory->save($user);
        $this->factory->timeEntry($user, '2030-09-08 13:00-03:00', '2030-09-08 14:10-03:00');
        $this->factory->timeEntry($user, '2030-09-09 00:00-03:00', '2030-09-09 00:25-03:00');
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/day/2030-09-08');

        self::assertResponseIsSuccessful();
        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('14:10', $body);
        self::assertStringNotContainsString('00:25', $body);
    }

    #[TestWith(['T'])]
    #[TestWith([' '])]
    public function testNightShiftOnTheDayWhereSummerTimeStartsAtMidnightEndsTheNextMorning(string $separator): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: 00:30 exists on the 9th, not on the 8th
        $zone = new DateTimeZone('America/Santiago');
        self::mockTime(new DateTimeImmutable('2030-09-10 12:00', $zone));
        $user = $this->factory->user();
        $user->setTimeZone('America/Santiago');
        $this->factory->save($user);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/new/2030-09-08');
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '2030-09-08' . $separator . '22:00';
        $form['time_entry[endTime]']   = '2030-09-08' . $separator . '00:30';
        $this->client->submit($form);

        self::assertResponseRedirects('/time-tracking/day/2030-09-08');
        $entry = $this->em->getRepository(TimeEntry::class)->findOneBy(['user' => $user]);
        self::assertSame('2030-09-09 00:30 -03:00', $entry?->getStoppedAt()?->setTimezone($zone)->format('Y-m-d H:i P'));
    }

    #[TestWith(['2030-03-31T02:30'])]
    #[TestWith(['2030-03-31 02:30'])]
    #[TestWith(['2030-03-31T02:30:00'])]
    public function testNightShiftFromTheDayOfTheSwitchToSummerTimeEndsInTheHourItSkips(string $end): void
    {
        // Berlin skips 02:00–03:00 on Sunday, 31 March 2030: 02:30 exists on 1 April, when the night shift ends
        $zone = new DateTimeZone('Europe/Berlin');
        self::mockTime(new DateTimeImmutable('2030-04-02 12:00', $zone));
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/new/2030-03-31');
        $form = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '2030-03-31T22:00';
        $form['time_entry[endTime]']   = $end;
        $this->client->submit($form);

        self::assertResponseRedirects('/time-tracking/day/2030-03-31');
        $entry = $this->em->getRepository(TimeEntry::class)->findOneBy(['user' => $user]);
        self::assertSame('2030-04-01 02:30 +02:00', $entry?->getStoppedAt()?->setTimezone($zone)->format('Y-m-d H:i P'));
    }

    #[TestWith(['2030-03-31T24:00'])]
    #[TestWith(['2030-02-31T10:00'])]
    #[TestWith(['2030-03-31T10:60'])]
    #[TestWith(['2030-03-31T25:00'])]
    #[TestWith(['2030-13-01T10:00'])]
    #[TestWith(['2030-03-32T10:00'])]
    #[TestWith(['2030-00-10T10:00'])]
    #[TestWith(['2030-03-31T10:00:60'])]
    #[TestWith(['2030-03-31T02:30:99'])]
    public function testATimeThatExistsOnNoDayIsAFieldError(string $end): void
    {
        self::mockTime(new DateTimeImmutable('2030-04-02 12:00', new DateTimeZone('Europe/Berlin')));
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/new/2030-03-31');
        $form = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '2030-03-31T09:00';
        $form['time_entry[endTime]']   = $end;
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertCount(0, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testAStartInTheSkippedHourCannotEndBeforeItStarts(): void
    {
        // Santiago skips 00:00–01:00 on 8 September 2030: a typed 00:30 becomes 01:30, after the end at 01:15
        self::mockTime(new DateTimeImmutable('2030-09-10 12:00', new DateTimeZone('America/Santiago')));
        $user = $this->factory->user();
        $user->setTimeZone('America/Santiago');
        $this->factory->save($user);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/time-tracking/entry/new/2030-09-08');
        $form = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = '2030-09-08T00:30';
        $form['time_entry[endTime]']   = '2030-09-08T01:15';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="time_entry"]', 'Das Ende muss nach dem Beginn liegen.');
        self::assertCount(0, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testNewEntryIsBlockedWhenEditingIsDisabled(): void
    {
        $user = $this->factory->user();
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $this->loginAs($user);

        $this->client->request('POST', '/time-tracking/entry/new/' . $this->today, ['time_entry' => []]);

        self::assertResponseRedirects('/');
        self::assertCount(0, $this->em->getRepository(TimeEntry::class)->findBy(['user' => $user]));
    }

    public function testDayViewRedirectsHomeWhenEditingIsDisabled(): void
    {
        $user = $this->factory->user();
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $this->loginAs($user);

        $this->client->request('GET', '/time-tracking/day/' . $this->today);

        self::assertResponseRedirects('/');
    }

    public function testSetWorkLocationForDay(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->workLocationType();
        $this->loginAs($user);
        $action = '/time-tracking/day/' . $this->today . '/location';

        $token = $this->csrfTokenFor('/time-tracking/day/' . $this->today, $action);
        $this->client->request('POST', $action, ['_token' => $token, 'location_type_id' => $type->getId()]);

        self::assertResponseRedirects('/time-tracking/day/' . $this->today);
        $this->assertFlash('success', 'flash.work_location_saved');
        $location = $this->em->getRepository(WorkLocation::class)->findOneBy(['user' => $user]);
        self::assertSame($type->getId(), $location?->getLocationType()->getId());
    }

    /**
     * @param string|null $end null clears the end time
     */
    private function submitEntryForm(string $url, string $start, ?string $end): Crawler
    {
        $crawler = $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        $form = $crawler->filter('form[name="time_entry"]')->form();
        $form['time_entry[startTime]'] = $this->today . 'T' . $start;
        $form['time_entry[endTime]']   = $end === null ? '' : $this->today . 'T' . $end;

        return $this->client->submit($form);
    }

    /**
     * The entry form takes wall-clock times of the app time zone, and entries are read back in it.
     */
    private function todayAt(string $time): string
    {
        return $this->today . ' ' . $time;
    }

    /**
     * Stored values are UTC, whatever the app time zone.
     */
    private function storedValue(TimeEntry $entry): string
    {
        return (string) $this->em->getConnection()->fetchOne('SELECT started_at FROM time_entry WHERE id = ?', [$entry->getId()]);
    }
}
