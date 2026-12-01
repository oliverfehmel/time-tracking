<?php

namespace App\Tests\Doctrine;

use App\Doctrine\UtcDateTimeImmutableType;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Platforms\MariaDBPlatform;
use PHPUnit\Framework\TestCase;

final class UtcDateTimeImmutableTypeTest extends TestCase
{
    private string $previousZone;

    protected function setUp(): void
    {
        $this->previousZone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->previousZone);
    }

    public function testStoresUtcWhateverZoneTheValueCarries(): void
    {
        $type     = new UtcDateTimeImmutableType();
        $platform = new MariaDBPlatform();

        self::assertSame('2026-11-05 07:15:00', $type->convertToDatabaseValue(new DateTimeImmutable('2026-11-05 08:15:00'), $platform));
        self::assertSame('2026-07-01 06:00:00', $type->convertToDatabaseValue(new DateTimeImmutable('2026-07-01 08:00:00'), $platform), 'summer time');
        self::assertSame('2026-11-05 07:15:00', $type->convertToDatabaseValue(new DateTimeImmutable('2026-11-05 07:15:00', new DateTimeZone('UTC')), $platform));
        self::assertNull($type->convertToDatabaseValue(null, $platform));
    }

    public function testReadsUtcIntoTheAppTimeZone(): void
    {
        $value = new UtcDateTimeImmutableType()->convertToPHPValue('2026-11-04 23:30:00', new MariaDBPlatform());

        self::assertSame('2026-11-05 00:30:00', $value->format('Y-m-d H:i:s'));
        self::assertSame('Europe/Berlin', $value->getTimezone()->getName());
    }
}
