<?php

namespace App\Tests\Api;

use App\Api\ApiDates;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ApiDatesTest extends TestCase
{
    private string $zone;

    protected function setUp(): void
    {
        $this->zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Berlin');
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->zone);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function validDateTimes(): iterable
    {
        yield 'UTC'                   => ['2026-11-05T09:00:00Z', '2026-11-05T10:00:00+01:00'];
        yield 'lower-case designators' => ['2026-11-05t09:00:00z', '2026-11-05T10:00:00+01:00'];
        yield 'fraction is dropped'   => ['2026-11-05T09:00:00.987654Z', '2026-11-05T10:00:00.000000+01:00'];
        yield 'largest offset'        => ['2026-11-05T23:59:00+23:59', '2026-11-05T01:00:00+01:00'];
        yield 'negative offset'       => ['2026-11-05T04:00:00-05:00', '2026-11-05T10:00:00+01:00'];
    }

    #[DataProvider('validDateTimes')]
    public function testParsesRfc3339IntoTheAppZone(string $input, string $expected): void
    {
        $format = str_contains($expected, '.') ? 'Y-m-d\TH:i:s.uP' : DATE_ATOM;
        self::assertSame($expected, ApiDates::tryParseDateTime($input)?->format($format));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidDateTimes(): iterable
    {
        yield 'no offset'            => ['2026-11-05T09:00:00'];
        yield 'offset hour 24'       => ['2026-11-05T10:00:00+24:00'];
        yield 'offset hour 25'       => ['2026-11-05T10:00:00+25:00'];
        yield 'offset minute 60'     => ['2026-11-05T10:00:00+14:60'];
        yield 'offset 99:99'         => ['2026-11-05T10:00:00+99:99'];
        yield 'impossible date'      => ['2026-02-30T08:00:00Z'];
        yield 'hour 24'              => ['2026-11-05T24:00:00Z'];
        yield 'second 60'            => ['2026-11-05T10:00:60Z'];
        yield 'without seconds'      => ['2026-11-05T10:00Z'];
    }

    #[DataProvider('invalidDateTimes')]
    public function testRejectsAnythingElse(string $input): void
    {
        self::assertNull(ApiDates::tryParseDateTime($input));
    }
}
