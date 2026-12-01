<?php

namespace App\Tests\Mcp;

use App\Tests\Support\AppTimeZone;
use App\Tests\Support\McpTestCase;
use DateTimeImmutable;

/**
 * The assistant works in the app time zone (here Europe/Berlin, UTC+1 in November): it reads and enters local times,
 * days start at local midnight, and the database keeps UTC. "now" is 2026-11-05 18:00 local time.
 */
final class TimeZoneTest extends McpTestCase
{
    use AppTimeZone;

    protected function setUp(): void
    {
        self::useAppTimeZone('Europe/Berlin');
        parent::setUp();
        // a DateTimeImmutable: a string would be resolved against the suite's UTC clock
        self::mockTime(new DateTimeImmutable('2026-11-05 18:00:00'));
    }

    public function testStatusAndTimesAreLocal(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-05 07:20', null);
        $this->actAs($me);

        $status = $this->callTool('get_status');

        self::assertSame('2026-11-05 18:00', $status['now']);
        self::assertSame('Europe/Berlin', $status['timeZone']);
        self::assertSame('2026-11-05 07:20', $status['timer']['startedAt']);
        self::assertSame('10:40', $status['timer']['runningFor']);
    }

    public function testEnteredTimesAreLocalAndStoredAsUtc(): void
    {
        $me    = $this->factory->user();
        $entry = $this->factory->timeEntry($me, '2026-11-05 08:00', null);
        $this->actAs($me);

        self::assertSame('2026-11-05 17:15', $this->callTool('stop_timer', ['endTime' => '17:15'])['stopped']['end']);
        self::assertSame('2026-11-05 16:15:00', $this->em->getConnection()->fetchOne('SELECT stopped_at FROM time_entry WHERE id = ?', [$entry->getId()]));
    }

    public function testDaysStartAtLocalMidnight(): void
    {
        $me = $this->factory->user();
        // 00:30 local time is still the previous day in UTC
        $this->factory->timeEntry($me, '2026-11-05 00:30', '2026-11-05 01:30');
        $this->factory->holiday('2026-11-05', [$me]);
        $this->actAs($me);

        $entries = $this->callTool('list_time_entries', ['from' => '2026-11-05'])['entries'];
        self::assertSame(['2026-11-05 00:30'], array_column($entries, 'start'));
        self::assertSame([], $this->callTool('list_time_entries', ['from' => '2026-11-04'])['entries']);

        self::assertSame(['2026-11-05'], array_column($this->callTool('list_holidays', ['from' => '2026-11-05', 'to' => '2026-11-05'])['holidays'], 'date'));
        self::assertSame('1:00', $this->callTool('get_status')['today']['worked']);
    }
}
