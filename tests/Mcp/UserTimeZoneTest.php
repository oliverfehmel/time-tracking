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
}
