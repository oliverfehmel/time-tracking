<?php

namespace App\Tests\Mcp;

use App\Tests\Support\McpTestCase;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Personal time zones: the assistant works in the caller's zone, and an admin sees another user's data in that user's
 * zone. The suite's default zone is UTC; "now" is 2026-11-05 18:00 UTC.
 */
final class UserTimeZoneTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new DateTimeImmutable('2026-11-05 18:00:00', new DateTimeZone('UTC')));
    }

    public function testTheCallerWorksInTheirPersonalTimeZone(): void
    {
        $me = $this->factory->user();
        $me->setTimeZone('America/New_York'); // UTC-5 in November
        $entry = $this->factory->timeEntry($me, '2026-11-05 13:00', null); // 08:00 in New York
        $this->actAs($me);

        $status = $this->callTool('get_status');
        self::assertSame('America/New_York', $status['timeZone']);
        self::assertSame('2026-11-05 13:00', $status['now']);
        self::assertSame('2026-11-05 08:00', $status['timer']['startedAt']);

        self::assertSame('2026-11-05 12:30', $this->callTool('stop_timer', ['endTime' => '12:30'])['stopped']['end']);
        self::assertSame('2026-11-05 17:30:00', $this->em->getConnection()->fetchOne('SELECT stopped_at FROM time_entry WHERE id = ?', [$entry->getId()]));
    }

    public function testAdminsSeeOtherUsersInTheirTimeZone(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo'); // UTC+9
        // 23:30 UTC on the 4th is 08:30 on the 5th in Tokyo
        $this->factory->timeEntry($tokyo, '2026-11-04 23:30', '2026-11-05 03:30');
        $this->actAs($this->factory->admin());

        $list = $this->callTool('list_time_entries', ['from' => '2026-11-05', 'userId' => $tokyo->getId()]);

        self::assertSame(['2026-11-05 08:30'], array_column($list['entries'], 'start'));
        self::assertSame(['2026-11-05 12:30'], array_column($list['entries'], 'end'));
    }

    public function testThePersonalTimeZoneDoesNotOutliveTheRequest(): void
    {
        $me = $this->factory->user();
        $me->setTimeZone('Asia/Tokyo');
        $this->actAs($me);

        self::assertSame('Asia/Tokyo', $this->callTool('get_status')['timeZone']);
        self::assertSame('UTC', date_default_timezone_get(), 'reset after the response was sent');
    }

    public function testReportAndTimerUseTheUsersDayEvenWhenTheClockRunsElsewhere(): void
    {
        // 01:00 UTC on the 6th is still Thursday the 5th, 20:00, in New York
        self::mockTime(new DateTimeImmutable('2026-11-06 01:00:00', new DateTimeZone('UTC')));
        $me = $this->factory->user();
        $me->setTimeZone('America/New_York');
        $home = $this->factory->workLocationType('mcp-ny-home');
        $this->actAs($me);

        $report = $this->callTool('get_time_report', ['year' => 2026, 'month' => 11]);
        self::assertSame('America/New_York', $report['timeZone']);
        // Mon 2nd – Thu 5th, 8 h each: Friday the 6th has not begun in New York
        self::assertSame('32:00', $report['months'][10]['target']);
        $days = array_column($report['days'], null, 'date');
        self::assertSame('8:00', $days['2026-11-05']['target']);
        self::assertSame('0:00', $days['2026-11-06']['target']);

        $started = $this->callTool('start_timer', ['workLocation' => $home->getName()]);
        self::assertSame('2026-11-05 20:00', $started['timer']['startedAt']);
        self::assertSame('2026-11-05', $started['workLocation']['date']);
    }

    public function testAdminsEditAnotherUsersEntryInTheirZone(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $entry = $this->factory->timeEntry($tokyo, '2026-11-04 23:30', '2026-11-05 03:30'); // 08:30–12:30 on the 5th in Tokyo
        $this->actAs($this->factory->admin());

        $updated = $this->callTool('update_time_entry', ['id' => $entry->getId(), 'start' => '09:00']);
        self::assertSame('Asia/Tokyo', $updated['timeZone']);
        self::assertSame('2026-11-05 09:00', $updated['entry']['start']);
        self::assertSame('3:30', $updated['entry']['duration']);
        self::assertSame('2026-11-05 00:00:00', $this->em->getConnection()->fetchOne('SELECT started_at FROM time_entry WHERE id = ?', [$entry->getId()]));

        $deleted = $this->callTool('delete_time_entry', ['id' => $entry->getId()]);
        self::assertSame('2026-11-05 09:00', $deleted['deleted']['start']);
    }

    public function testAdminListOfUsersNamesTheirZones(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $plain = $this->factory->user();
        $this->actAs($this->factory->admin());

        $zones = array_column($this->callTool('admin_list_users')['users'], 'timeZone', 'id');

        self::assertSame('Asia/Tokyo', $zones[$tokyo->getId()]);
        self::assertSame('UTC', $zones[$plain->getId()], 'the default');
    }

    public function testEveryCallOfABatchStartsInTheCallersZone(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $admin = $this->factory->admin();
        $this->actAs($admin);

        // One HTTP request: a call for the Tokyo user, then one for the admin (default zone UTC)
        $this->send([
            ['jsonrpc' => '2.0', 'id' => 101, 'method' => 'tools/call', 'params' => ['name' => 'list_time_entries', 'arguments' => ['userId' => $tokyo->getId()]]],
            ['jsonrpc' => '2.0', 'id' => 102, 'method' => 'tools/call', 'params' => ['name' => 'create_time_entry', 'arguments' => ['date' => '2026-11-04', 'start' => '09:00', 'end' => '10:00']]],
        ]);

        self::assertSame(
            '2026-11-04 09:00:00',
            $this->em->getConnection()->fetchOne('SELECT started_at FROM time_entry WHERE user_id = ?', [$admin->getId()]),
            'the admin\'s own entry in their own zone, not Tokyo',
        );
    }

    public function testAdminsRecordDataForAnotherUserInTheirZone(): void
    {
        // "now" is 18:00 UTC on the 5th = 03:00 on the 6th in Tokyo
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $office = $this->factory->workLocationType('mcp-tokyo-office');
        $this->actAs($this->factory->admin());

        $created = $this->callTool('create_time_entry', ['date' => '2026-11-05', 'start' => '09:00', 'end' => '10:00', 'userId' => $tokyo->getId()]);
        self::assertSame('Asia/Tokyo', $created['timeZone']);
        self::assertSame('2026-11-05 00:00:00', $this->em->getConnection()->fetchOne('SELECT started_at FROM time_entry WHERE user_id = ?', [$tokyo->getId()]));

        $location = $this->callTool('set_work_location', ['location' => $office->getName(), 'userId' => $tokyo->getId()]);
        self::assertSame('2026-11-06', $location['date'], 'today of the Tokyo user');
    }

    /**
     * A bare end time is checked on the day it ends up on: on the night of the switch to summer time, 02:30 exists the
     * next morning but not on the night itself.
     */
    public function testNightShiftsAroundTheSwitchToSummerTime(): void
    {
        $me = $this->factory->admin(); // no edit locks for March
        $me->setTimeZone('Europe/Berlin');
        $this->actAs($me);

        $created = $this->callTool('create_time_entry', ['date' => '2026-03-29', 'start' => '22:00', 'end' => '02:30']);
        self::assertSame('2026-03-30 02:30', $created['entry']['end']);
        self::assertSame('4:30', $created['entry']['duration']);

        // Ending in the gap (the night of the switch, 02:30 does not exist) is refused instead of moved to 03:30
        self::assertStringContainsString('Ungültige Zeitangabe „02:30“', $this->toolError('create_time_entry', ['date' => '2026-03-28', 'start' => '22:00', 'end' => '02:30']));
        // The same through the next-day choice of an update (stored as 03:30 the next morning before)
        $evening = $this->callTool('create_time_entry', ['date' => '2026-03-28', 'start' => '20:00', 'end' => '23:00']);
        self::assertStringContainsString('Ungültige Zeitangabe „02:30“', $this->toolError('update_time_entry', ['id' => $evening['entry']['id'], 'end' => '02:30']));
        self::assertSame('2026-03-28 23:00', $this->callTool('list_time_entries', ['from' => '2026-03-28', 'to' => '2026-03-28'])['entries'][0]['end']);
    }

    public function testTimerIsStoppedTheMorningAfterTheSwitchToSummerTime(): void
    {
        self::mockTime(new DateTimeImmutable('2026-03-30 01:00:00', new DateTimeZone('UTC'))); // 03:00 in Berlin
        $me = $this->factory->user();
        $me->setTimeZone('Europe/Berlin');
        $this->factory->timeEntry($me, '2026-03-29 20:00', null); // 22:00 in Berlin
        $this->actAs($me);

        // 02:30 does not exist on the 29th, so it must not be refused before the next morning is chosen
        self::assertSame('2026-03-30 02:30', $this->callTool('stop_timer', ['endTime' => '02:30'])['stopped']['end']);
    }

    public function testTimerTimesInTheGapAreRefusedNotMovedToAnotherDay(): void
    {
        self::mockTime(new DateTimeImmutable('2026-03-29 01:10:00', new DateTimeZone('UTC'))); // 03:10 in Berlin
        $me = $this->factory->admin(); // may change past times
        $me->setTimeZone('Europe/Berlin');
        $this->actAs($me);

        // 02:30 does not exist today; it must not become yesterday's 02:30 (a timer running for almost a day)
        self::assertStringContainsString('Ungültige Zeitangabe „02:30“', $this->toolError('start_timer', ['startTime' => '02:30']));
        self::assertFalse($this->callTool('get_status')['timer']['running']);

        // A timer started after the gap and stopped "02:30" the next morning ends then
        $this->callTool('start_timer', ['startTime' => '03:05']);
        self::mockTime(new DateTimeImmutable('2026-03-30 03:00:00', new DateTimeZone('UTC'))); // 05:00 in Berlin
        self::assertSame('2026-03-30 02:30', $this->callTool('stop_timer', ['endTime' => '02:30'])['stopped']['end']);
    }
}
