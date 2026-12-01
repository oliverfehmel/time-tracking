<?php

namespace App\Tests\Api;

use App\Tests\Support\ApiTestCase;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Personal time zones in the REST API. The suite's default zone is UTC.
 */
final class UserTimeZoneTest extends ApiTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime(new DateTimeImmutable('2026-11-05 18:00:00', new DateTimeZone('UTC')));
    }

    public function testMeReportsTheEffectiveZone(): void
    {
        $me = $this->factory->user();
        $this->actAs($me);
        self::assertSame('UTC', $this->api('GET', '/api/v1/me')['data']['timeZone']);

        $me->setTimeZone('America/New_York');
        $this->em->flush();
        self::assertSame('America/New_York', $this->api('GET', '/api/v1/me')['data']['timeZone']);
    }

    public function testAdminsReadOtherUsersInTheirZone(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $this->factory->timeEntry($tokyo, '2026-11-04 23:30', '2026-11-05 03:30'); // 08:30–12:30 on the 5th in Tokyo
        $this->actAs($this->factory->admin());

        $entries = $this->api('GET', '/api/v1/time-entries?from=2026-11-05&to=2026-11-05&userId=' . $tokyo->getId())['data'];

        self::assertSame(['2026-11-05T08:30:00+09:00'], array_column($entries, 'startedAt'));
    }

    public function testAdminsReadAnotherUsersReportAndEntriesInTheirZone(): void
    {
        $tokyo = $this->factory->user();
        $tokyo->setTimeZone('Asia/Tokyo');
        $entry = $this->factory->timeEntry($tokyo, '2026-11-04 23:30', '2026-11-05 03:30'); // 08:30–12:30 on the 5th in Tokyo
        $this->actAs($this->factory->admin());

        $days = array_column($this->api('GET', '/api/v1/users/' . $tokyo->getId() . '/time-report/2026')['data']['months'][10]['days'], null, 'date');
        self::assertSame(14400, $days['2026-11-05']['istSeconds'], 'the whole entry on the 5th');
        self::assertSame(0, $days['2026-11-04']['istSeconds']);

        self::assertSame('2026-11-05T08:30:00+09:00', $this->api('GET', '/api/v1/time-entries/' . $entry->getId())['data']['startedAt']);
        self::assertSame('Asia/Tokyo', $this->api('GET', '/api/v1/users/' . $tokyo->getId())['data']['timeZone']);
    }
}
