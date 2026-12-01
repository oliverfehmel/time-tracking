<?php

namespace App\Tests\Api;

use App\Tests\Support\ApiTestCase;
use App\Tests\Support\AppTimeZone;
use DateTimeImmutable;

/**
 * The REST API in the app time zone Europe/Berlin (UTC+1 in November): points in time carry the local offset, day
 * filters mean local days, and the database keeps UTC.
 */
final class TimeZoneTest extends ApiTestCase
{
    use AppTimeZone;

    protected function setUp(): void
    {
        self::useAppTimeZone('Europe/Berlin');
        parent::setUp();
        self::mockTime(new DateTimeImmutable('2026-11-05 18:00:00'));
    }

    public function testTimesCarryTheLocalOffsetAndDaysAreLocal(): void
    {
        $me = $this->actAs($this->factory->user());
        $this->factory->timeEntry($me, '2026-11-05 00:30', '2026-11-05 01:30');
        $this->factory->holiday('2026-11-05', [$me]);

        $entries = $this->api('GET', '/api/v1/time-entries?from=2026-11-05&to=2026-11-05')['data'];
        self::assertSame(['2026-11-05T00:30:00+01:00'], array_column($entries, 'startedAt'));
        self::assertSame([], $this->api('GET', '/api/v1/time-entries?from=2026-11-04&to=2026-11-04')['data']);
        self::assertCount(1, $this->api('GET', '/api/v1/holidays?from=2026-11-05&to=2026-11-05')['data']);

        $created = $this->api('POST', '/api/v1/time-entries', ['startedAt' => '2026-11-03T08:00:00Z', 'stoppedAt' => '2026-11-03T09:00:00Z']);
        self::assertSame('2026-11-03T09:00:00+01:00', $created['data']['startedAt']);
        self::assertSame('2026-11-03 08:00:00', $this->em->getConnection()->fetchOne('SELECT started_at FROM time_entry WHERE id = ?', [$created['data']['id']]));
    }
}
