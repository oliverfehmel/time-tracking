<?php

namespace App\Tests\Mcp;

use App\Entity\ApiToken;
use App\Entity\TimeEntry;
use App\Entity\WorkLocation;
use App\Security\ApiTokenManager;
use App\Tests\Support\McpTestCase;

/**
 * Timer, time entries, work locations and the time report through MCP. "now" is Thursday 2026-11-05 18:00 (UTC).
 */
final class TimeToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 18:00:00');
    }

    public function testStatusTellsTheDateAndTheRunningTimer(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', '2026-11-05 12:00');
        $this->factory->timeEntry($me, '2026-11-05 13:00', null);
        $this->actAs($me);

        $status = $this->callTool('get_status');

        self::assertSame('2026-11-05 18:00', $status['now']);
        self::assertSame('Thursday', $status['weekday']);
        self::assertSame($me->getId(), $status['user']['id']);
        self::assertTrue($status['permissions']['write']);
        self::assertTrue($status['timer']['running']);
        self::assertSame('2026-11-05 13:00', $status['timer']['startedAt']);
        self::assertSame('5:00', $status['timer']['runningFor']);
        // 9 h gross, 30 min default break deduction depends on the settings (0 in tests)
        self::assertSame('9:00', $status['today']['worked']);
        // Like the dashboard, the balance of this year: Soll of the 221 weekdays up to today at 8 h, worked 9 h
        self::assertSame('-1759:00', $status['overtimeBalance']);
        self::assertFalse($status['carryOver']);
    }

    public function testStatusDaysBeginAtMidnightAlsoWhereSummerTimeStartsAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: that day starts at 01:00, the next one at 00:00 again
        self::mockTime(new \DateTimeImmutable('2030-09-08 15:00', new \DateTimeZone('America/Santiago')));
        $me = $this->factory->user();
        $me->setTimeZone('America/Santiago');
        $this->factory->save($me);
        $this->factory->timeEntry($me, '2030-09-08 13:00-03:00', '2030-09-08 14:00-03:00');
        // Entered in advance for the next day, and the first hour of the month
        $this->factory->timeEntry($me, '2030-09-09 00:00-03:00', '2030-09-09 00:30-03:00');
        $this->factory->timeEntry($me, '2030-09-01 00:00-04:00', '2030-09-01 01:00-04:00');
        $this->actAs($me);

        $status = $this->callTool('get_status');

        self::assertSame('1:00', $status['today']['worked']);
        self::assertSame('2:30', $status['month']['worked']);
    }

    public function testStatusMonthEndsAtMidnightAlsoWhenItsFirstDayBeginsAtOneOClock(): void
    {
        // Asunción skipped 00:00–01:00 on Sunday, 1 October 2023: October began at 01:00, November at 00:00 again
        self::mockTime(new \DateTimeImmutable('2023-10-01 15:00', new \DateTimeZone('America/Asuncion')));
        $me = $this->factory->user();
        $me->setTimeZone('America/Asuncion');
        $this->factory->save($me);
        $this->factory->timeEntry($me, '2023-10-01 13:00-03:00', '2023-10-01 14:00-03:00');
        // Entered in advance for the first half hour of November: not October's
        $this->factory->timeEntry($me, '2023-11-01 00:00-03:00', '2023-11-01 00:30-03:00');
        $this->actAs($me);

        self::assertSame('1:00', $this->callTool('get_status')['month']['worked']);
    }

    public function testListedDaysBeginAndEndAtMidnightAlsoWhereSummerTimeStartsAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: that day starts at 01:00, the next one at 00:00 again
        self::mockTime(new \DateTimeImmutable('2030-09-08 15:00', new \DateTimeZone('America/Santiago')));
        $me = $this->factory->user();
        $me->setTimeZone('America/Santiago');
        $this->factory->save($me);
        $this->factory->timeEntry($me, '2030-09-07 00:00-04:00', '2030-09-07 00:20-04:00');
        $this->factory->timeEntry($me, '2030-09-08 13:00-03:00', '2030-09-08 14:00-03:00');
        $this->factory->timeEntry($me, '2030-09-09 00:00-03:00', '2030-09-09 00:30-03:00');
        $this->actAs($me);

        $switchDay = $this->callTool('list_time_entries', ['from' => '2030-09-08']);
        self::assertSame(['2030-09-08 13:00'], array_column($switchDay['entries'], 'start'));
        // "yesterday" seen from the switch day is the whole 7 September, from midnight on
        $yesterday = $this->callTool('list_time_entries', ['from' => 'yesterday']);
        self::assertSame(['2030-09-07 00:00'], array_column($yesterday['entries'], 'start'));
    }

    public function testStatusTellsTheOvertimeBalanceAcrossTheYearsWithCarryOver(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $me = $this->factory->user();
        $me->setBalanceStartDate(new \DateTimeImmutable('2026-11-05'));
        $me->setOpeningBalanceMinutes(-90);
        $this->factory->save($me);
        $this->factory->timeEntry($me, '2026-11-05 08:00', '2026-11-05 17:00');
        $this->actAs($me);

        $status = $this->callTool('get_status');

        self::assertSame('-0:30', $status['overtimeBalance']);
        self::assertTrue($status['carryOver']);
    }

    public function testStatusHasNoOvertimeBalanceBeforeItStarts(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $me = $this->factory->user();
        $me->setBalanceStartDate(new \DateTimeImmutable('2027-02-01'));
        $this->factory->save($me);
        $this->actAs($me);

        self::assertNull($this->callTool('get_status')['overtimeBalance']);
    }

    public function testForgottenStopIsFixedWithTheRealEndTime(): void
    {
        $me    = $this->factory->user();
        $entry = $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        $result = $this->callTool('stop_timer', ['endTime' => '17:15']);

        self::assertSame('2026-11-05 17:15', $result['stopped']['end']);
        self::assertSame('9:15', $result['stopped']['duration']);
        self::assertSame('2026-11-05 17:15:00', $this->reload($entry)->getStoppedAt()->format('Y-m-d H:i:s'));
    }

    public function testTimerForgottenOvernightIsStoppedOnItsStartDay(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-04 08:00', null);
        $this->actAs($me);

        $result = $this->callTool('stop_timer', ['endTime' => '16:30']);

        self::assertSame('2026-11-04 16:30', $result['stopped']['end']);
    }

    public function testStopWithoutTimerIsAToolError(): void
    {
        $this->actAs($this->factory->user());

        self::assertStringContainsString('no_running_timer', $this->toolError('stop_timer'));
    }

    public function testStopRulesAreReportedAsToolErrors(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        self::assertStringContainsString('timer_stop_before_start', $this->toolError('stop_timer', ['endTime' => '07:00']));
        self::assertStringContainsString('time_in_future', $this->toolError('stop_timer', ['endTime' => '19:00']));
        self::assertStringContainsString('HH:MM', $this->toolError('stop_timer', ['endTime' => 'half past five']));
    }

    public function testEarlierTimesFollowTheEditLocksForRegularUsersButNotForAdmins(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $me    = $this->factory->user();
        $admin = $this->factory->admin();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->factory->timeEntry($admin, '2026-11-05 08:00', null);
        $manager   = static::getContainer()->get(ApiTokenManager::class);
        [, $admins] = $manager->create($admin, 'mcp test', ApiToken::SCOPE_READ_WRITE, null);

        $this->actAs($me);
        self::assertFalse($this->callTool('get_status')['permissions']['changePastTimes']);
        self::assertStringContainsString('time_editing_disabled', $this->toolError('stop_timer', ['endTime' => '17:00']));
        self::assertSame('2026-11-05 18:00', $this->callTool('stop_timer')['stopped']['end']);

        $this->withBearer($admins);
        $this->initialize();
        self::assertSame('2026-11-05 17:00', $this->callTool('stop_timer', ['endTime' => '17:00'])['stopped']['end']);
    }

    public function testTheCurrentTimeIsNotAChangeOfPastTimes(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        // The model repeats the HH:MM it got from get_status
        self::assertSame('2026-11-05 18:00', $this->callTool('stop_timer', ['endTime' => '18:00'])['stopped']['end']);
        self::assertTrue($this->callTool('start_timer', ['startTime' => '18:00'])['timer']['running']);
    }

    public function testStopSplitsTheTimerAroundAnEntryRecordedMeanwhile(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->factory->timeEntry($me, '2026-11-05 12:00', '2026-11-05 13:00');
        $this->actAs($me);

        $result = $this->callTool('stop_timer', ['endTime' => '17:15']);

        self::assertTrue($result['split']);
        self::assertSame(['2026-11-05 08:00', '2026-11-05 13:00'], array_column($result['entries'], 'start'));
        self::assertSame(['2026-11-05 12:00', '2026-11-05 17:15'], array_column($result['entries'], 'end'));
        // 4:00 + 1:00 meeting + 4:15, nothing lost
        self::assertSame('9:15', $result['todayWorked']);
    }

    public function testTheCurrentTimeFromAnEarlierStatusStillMeansNow(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        // get_status said 18:00 a little earlier (minute precision + round trip)
        self::mockTime('2026-11-05 18:02:30');
        self::assertSame('2026-11-05 18:02', $this->callTool('stop_timer', ['endTime' => '18:00'])['stopped']['end']);
    }

    public function testNightShiftIsStoppedOnTheNextMorning(): void
    {
        self::mockTime('2026-11-05 06:30:00');
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-04 22:00', null);
        $this->actAs($me);

        $result = $this->callTool('stop_timer', ['endTime' => '06:00']);

        self::assertSame('2026-11-05 06:00', $result['stopped']['end']);
        self::assertSame('8:00', $result['stopped']['duration']);
    }

    public function testUnknownWorkLocationDoesNotStartTheTimer(): void
    {
        $this->actAs($this->factory->user());

        self::assertStringContainsString('Unbekannter Arbeitsort', $this->toolError('start_timer', ['workLocation' => 'Mond']));
        self::assertFalse($this->callTool('get_status')['timer']['running']);
    }

    public function testRefusedWorkLocationStillStartsTheTimer(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $me   = $this->factory->user();
        $home = $this->factory->workLocationType('mcp-home');
        $this->actAs($me);

        $result = $this->callTool('start_timer', ['workLocation' => $home->getName()]);

        self::assertTrue($result['timer']['running']);
        self::assertStringContainsString('time_editing_disabled', $result['workLocationError']);
        self::assertArrayNotHasKey('workLocation', $result);
    }

    public function testStartTimerWithEarlierStartAndWorkLocation(): void
    {
        $me   = $this->factory->user();
        $home = $this->factory->workLocationType('mcp-home');
        $this->actAs($me);

        $result = $this->callTool('start_timer', ['startTime' => '08:15', 'workLocation' => $home->getName()]);

        self::assertTrue($result['timer']['running']);
        self::assertSame('2026-11-05 08:15', $result['timer']['startedAt']);
        self::assertSame($home->getName(), $result['workLocation']['workLocation']);
        self::assertStringContainsString('timer_already_running', $this->toolError('start_timer'));
    }

    public function testStopNowSplitsTheTimerAroundAnEntryRecordedMeanwhile(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->factory->timeEntry($me, '2026-11-05 12:00', '2026-11-05 13:00');
        $this->actAs($me);

        $result = $this->callTool('stop_timer');

        self::assertTrue($result['split']);
        self::assertSame(['2026-11-05 12:00', '2026-11-05 18:00'], array_column($result['entries'], 'end'));
        self::assertSame('10:00', $result['todayWorked'], 'the meeting is not counted twice');
    }

    public function testUsersWhoMayChangePastTimesGetTheStatedStopTime(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => true]);
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        self::assertSame('2026-11-05 17:58', $this->callTool('stop_timer', ['endTime' => '17:58'])['stopped']['end']);
    }

    public function testBareStartTimeInTheFutureMeansYesterday(): void
    {
        self::mockTime('2026-11-05 00:10:00');
        $this->actAs($this->factory->user());

        self::assertSame('2026-11-04 23:30', $this->callTool('start_timer', ['startTime' => '23:30'])['timer']['startedAt']);
    }

    public function testBareEndBeforeStartMeansANightShiftOnTheNextDay(): void
    {
        $me = $this->factory->user();
        $this->actAs($me);

        $created = $this->callTool('create_time_entry', ['date' => '2026-11-03', 'start' => '22:00', 'end' => '06:00']);
        self::assertSame('2026-11-04 06:00', $created['entry']['end']);

        $updated = $this->callTool('update_time_entry', ['id' => $created['entry']['id'], 'end' => '05:30']);
        self::assertSame('2026-11-04 05:30', $updated['entry']['end']);

        // More than 12 hours is a typo, not a shift
        self::assertStringContainsString('Ende', $this->toolError('create_time_entry', ['date' => '2026-11-02', 'start' => '12:00', 'end' => '10:00']));
    }

    public function testDefaultWorkLocationOnlyAppliesToDaysWithEntries(): void
    {
        $this->actAs($this->factory->user()); // the migrations seed a default location type

        self::assertNull($this->callTool('get_status')['today']['workLocation']);

        $this->callTool('start_timer');
        $today = $this->callTool('get_status')['today'];
        self::assertNotNull($today['workLocation']);
        self::assertTrue($today['workLocationIsDefault']);
    }

    public function testTimeEntryLifecycle(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-04 08:00', '2026-11-04 12:00');
        $this->actAs($me);

        $created = $this->callTool('create_time_entry', ['date' => 'yesterday', 'start' => '11:00', 'end' => '15:30']);
        self::assertTrue($created['adjusted']);
        self::assertSame('2026-11-04 12:00', $created['entry']['start']);
        self::assertSame('2026-11-04 15:30', $created['entry']['end']);

        $list = $this->callTool('list_time_entries', ['from' => '2026-11-04']);
        self::assertCount(2, $list['entries']);
        self::assertFalse($list['truncated']);

        $updated = $this->callTool('update_time_entry', ['id' => $created['entry']['id'], 'end' => '16:00']);
        self::assertSame('2026-11-04 16:00', $updated['entry']['end']);
        self::assertStringContainsString('Ende', $this->toolError('update_time_entry', ['id' => $created['entry']['id'], 'end' => '10:00']));

        $this->callTool('delete_time_entry', ['id' => $created['entry']['id']]);
        self::assertCount(1, $this->callTool('list_time_entries', ['from' => '2026-11-04'])['entries']);
        self::assertNull($this->em->find(TimeEntry::class, $created['entry']['id']));
    }

    public function testRegularUsersOnlyReachTheirOwnEntries(): void
    {
        $me    = $this->factory->user();
        $other = $this->factory->user();
        $entry = $this->factory->timeEntry($other, '2026-11-04 08:00', '2026-11-04 12:00');
        $this->actAs($me);

        self::assertStringContainsString('Nicht gefunden', $this->toolError('delete_time_entry', ['id' => $entry->getId()]));
        self::assertStringContainsString('Admins', $this->toolError('list_time_entries', ['userId' => $other->getId()]));
        self::assertNotNull($this->reload($entry));
    }

    public function testAdminsWorkOnOtherUsers(): void
    {
        $other = $this->factory->user();
        $this->factory->timeEntry($other, '2026-11-04 08:00', '2026-11-04 12:00');
        $this->actAs($this->factory->admin());

        $list = $this->callTool('list_time_entries', ['from' => 'yesterday', 'userId' => $other->getId()]);

        self::assertSame($other->getId(), $list['userId']);
        self::assertCount(1, $list['entries']);
    }

    public function testWorkLocationIsSetByNameAndCleared(): void
    {
        $me = $this->factory->user();
        $this->factory->workLocationType('mcp-office');
        $home = $this->factory->workLocationType('mcp-home');
        $this->actAs($me);

        self::assertContains($home->getName(), array_column($this->callTool('list_work_location_types')['types'], 'name'));
        self::assertSame($home->getName(), $this->callTool('set_work_location', ['location' => 'MCP-HOME'])['workLocation']);
        self::assertSame($home->getName(), $this->callTool('get_status')['today']['workLocation']);
        self::assertStringContainsString('Unbekannter Arbeitsort', $this->toolError('set_work_location', ['location' => 'Mond']));

        self::assertTrue($this->callTool('clear_work_location')['removed']);
        self::assertSame(0, $this->em->getRepository(WorkLocation::class)->count(['user' => $me]));
    }

    public function testTimeReportWithDays(): void
    {
        $me = $this->factory->user(dailyWorkMinutes: 480);
        $this->factory->timeEntry($me, '2026-11-02 08:00', '2026-11-02 18:00');
        $this->actAs($me);

        $report = $this->callTool('get_time_report', ['month' => 11]);

        self::assertSame(2026, $report['year']);
        self::assertCount(12, $report['months']);
        self::assertSame('2026-11', $report['months'][10]['month']);
        self::assertSame('2026-11-02', $report['days'][1]['date']);
        self::assertSame('10:00', $report['days'][1]['worked']);
        self::assertSame('+2:00', $report['days'][1]['balance']);
    }

    public function testListRangeIsLimitedTo93Days(): void
    {
        $this->actAs($this->factory->user(), ApiToken::SCOPE_READ);

        $longest = $this->callTool('list_time_entries', ['from' => '2026-08-01', 'to' => '2026-11-01']);
        self::assertSame(['2026-08-01', '2026-11-01'], [$longest['from'], $longest['to']]);
        self::assertStringContainsString('höchstens 93 Tage', $this->toolError('list_time_entries', ['from' => '2026-08-01', 'to' => '2026-11-02']));
        self::assertStringContainsString('Ungültiger Zeitraum', $this->toolError('list_time_entries', ['from' => 'today', 'to' => 'yesterday']));
        self::assertStringContainsString('Ungültiges Datum', $this->toolError('list_time_entries', ['from' => '2026-11-31']));
    }

    public function testReadOnlyCredentialReadsStatusAndEntries(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 08:00', '2026-11-05 09:00');
        $this->actAs($me, ApiToken::SCOPE_READ);

        self::assertSame('1:00', $this->callTool('get_status')['today']['worked']);
        self::assertCount(1, $this->callTool('list_time_entries')['entries']);
    }

    public function testRunningEntryIsOnlyChangedWithStopTimer(): void
    {
        $me    = $this->factory->user();
        $entry = $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        self::assertStringContainsString('stop_timer', $this->toolError('update_time_entry', ['id' => $entry->getId(), 'start' => '07:00']));
        self::assertSame('08:00', $this->reload($entry)->getStartedAt()->format('H:i'));
    }

    public function testEntryRulesAreReportedAsToolErrors(): void
    {
        $me     = $this->factory->user();
        $old    = $this->factory->timeEntry($me, '2026-09-30 08:00', '2026-09-30 12:00');
        $recent = $this->factory->timeEntry($me, '2026-11-04 08:00', '2026-11-04 12:00');
        $this->actAs($me);

        self::assertStringContainsString('(time_range_fully_overlaps)', $this->toolError('create_time_entry', ['date' => 'yesterday', 'start' => '09:00', 'end' => '11:00']));
        self::assertStringContainsString('(month_not_editable)', $this->toolError('create_time_entry', ['date' => '2026-09-29', 'start' => '08:00', 'end' => '09:00']));
        self::assertStringContainsString('(month_not_editable)', $this->toolError('update_time_entry', ['id' => $old->getId(), 'end' => '13:00']));
        self::assertStringContainsString('(month_not_editable)', $this->toolError('update_time_entry', ['id' => $recent->getId(), 'start' => '2026-09-30 13:00', 'end' => '2026-09-30 14:00']));
        self::assertStringContainsString('(month_not_editable)', $this->toolError('delete_time_entry', ['id' => $old->getId()]));
        self::assertStringContainsString('Ungültige Zeitangabe', $this->toolError('create_time_entry', ['start' => '8 Uhr', 'end' => '09:00']));
        // Rolled over to March 2nd before: now refused, nothing is recorded
        self::assertStringContainsString('Ungültige Zeitangabe', $this->toolError('create_time_entry', ['start' => '2026-02-30T08:00:00Z', 'end' => '2026-02-30T09:00:00Z']));

        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        self::assertStringContainsString('(time_editing_disabled)', $this->toolError('create_time_entry', ['start' => '13:00', 'end' => '14:00']));
        self::assertStringContainsString('(time_editing_disabled)', $this->toolError('delete_time_entry', ['id' => $recent->getId()]));

        $this->em->clear();
        self::assertSame('12:00', $this->em->find(TimeEntry::class, $old->getId())->getStoppedAt()->format('H:i'));
        self::assertSame('2026-11-04 08:00', $this->em->find(TimeEntry::class, $recent->getId())->getStartedAt()->format('Y-m-d H:i'));
        self::assertSame(2, $this->em->getRepository(TimeEntry::class)->count(['user' => $me->getId()]));
    }

    public function testAdminsChangeOtherUsersEntriesWithoutLocks(): void
    {
        $other = $this->factory->user();
        $entry = $this->factory->timeEntry($other, '2026-03-02 08:00', '2026-03-02 12:00');
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        $this->actAs($this->factory->admin());

        $created = $this->callTool('create_time_entry', ['date' => '2026-03-03', 'start' => '08:00', 'end' => '10:00', 'userId' => $other->getId()]);
        self::assertSame('2026-03-03 10:00', $created['entry']['end']);
        self::assertSame('2026-03-02 13:00', $this->callTool('update_time_entry', ['id' => $entry->getId(), 'end' => '13:00'])['entry']['end']);
        self::assertSame($entry->getId(), $this->callTool('delete_time_entry', ['id' => $entry->getId()])['deleted']['id']);

        self::assertStringContainsString('Nicht gefunden', $this->toolError('delete_time_entry', ['id' => $entry->getId()]));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('list_time_entries', ['userId' => 999999]));
        self::assertSame(1, $this->em->getRepository(TimeEntry::class)->count(['user' => $other->getId()]));
    }
}
