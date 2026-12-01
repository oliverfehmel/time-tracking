<?php

namespace App\Tests\Clock;

use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

final class CurrentZoneClockTest extends DatabaseTestCase
{
    public function testFollowsTheCurrentZoneEvenAfterTheFirstCall(): void
    {
        self::mockTime(new DateTimeImmutable('2026-11-06 01:00:00', new DateTimeZone('UTC')));
        $clock = $this->service(ClockInterface::class);
        self::assertSame('UTC', $clock->now()->getTimezone()->getName());

        date_default_timezone_set('America/New_York');
        try {
            $now = $clock->now();
            self::assertSame('America/New_York', $now->getTimezone()->getName());
            self::assertSame('2026-11-05 20:00', $now->format('Y-m-d H:i'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }

    public function testWithTimeZoneReturnsAFixedClock(): void
    {
        self::mockTime(new DateTimeImmutable('2026-11-06 01:00:00', new DateTimeZone('UTC')));
        $fixed = $this->service(ClockInterface::class)->withTimeZone('Asia/Tokyo');

        date_default_timezone_set('America/New_York');
        try {
            self::assertSame('2026-11-06 10:00 Asia/Tokyo', $fixed->now()->format('Y-m-d H:i e'));
        } finally {
            date_default_timezone_set('UTC');
        }
    }
}
