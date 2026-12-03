<?php

namespace App\Tests\Service;

use App\Service\LocalDay;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Santiago skips 00:00–01:00 on Sunday, 8 September 2030 (summer time starts at midnight) and repeats 23:00–24:00 on
 * Saturday, 6 April 2030 (it ends at midnight).
 */
final class LocalDayTest extends TestCase
{
    private const string ZONE = 'America/Santiago';

    #[DataProvider('starts')]
    public function testStartIsTheFirstMomentOfTheDay(string $at, string $expected): void
    {
        self::assertSame($expected, self::format(LocalDay::start(self::at($at))));
    }

    /** @return iterable<string, array{string, string}> */
    public static function starts(): iterable
    {
        yield 'normal day'                  => ['2030-09-07 15:00', '2030-09-07 00:00 -04:00'];
        yield 'summer time starts at 00:00' => ['2030-09-08 15:00', '2030-09-08 01:00 -03:00'];
        yield 'after the switch'            => ['2030-09-09 00:10', '2030-09-09 00:00 -03:00'];
        yield 'summer time ends at 24:00'   => ['2030-04-06 23:30', '2030-04-06 00:00 -03:00'];
    }

    #[DataProvider('shifts')]
    public function testShiftLandsOnTheStartOfTheDay(string $at, string $modifier, string $expected): void
    {
        self::assertSame($expected, self::format(LocalDay::shift(self::at($at), $modifier)));
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function shifts(): iterable
    {
        yield 'into the gap'                => ['2030-09-07 00:00', '+1 day', '2030-09-08 01:00 -03:00'];
        yield 'out of the gap'              => ['2030-09-08 01:00', '+1 day', '2030-09-09 00:00 -03:00'];
        yield 'back from after the gap'     => ['2030-09-08 01:00', '-1 day', '2030-09-07 00:00 -04:00'];
        yield 'a month from the gap'        => ['2030-09-08 01:00', '+1 month', '2030-10-08 00:00 -03:00'];
        yield 'first day of the month'      => ['2030-09-08 01:00', 'first day of this month', '2030-09-01 00:00 -04:00'];
        yield 'monday of the week'          => ['2030-09-08 01:00', 'monday this week', '2030-09-02 00:00 -04:00'];
        yield 'over the end of summer time' => ['2030-04-06 00:00', '+1 day', '2030-04-07 00:00 -04:00'];
    }

    public function testNextIsTheStartOfTheFollowingDay(): void
    {
        self::assertSame('2030-09-09 00:00 -03:00', self::format(LocalDay::next(self::at('2030-09-08 01:00'))));
        self::assertSame('2030-09-08 01:00 -03:00', self::format(LocalDay::next(self::at('2030-09-07 23:59'))));
    }

    public function testKeepsTheZoneOfTheValue(): void
    {
        $utc = new DateTimeImmutable('2030-09-08 02:00', new DateTimeZone('UTC'));

        self::assertSame('2030-09-08 00:00 +00:00', LocalDay::start($utc)->format('Y-m-d H:i P'));
        self::assertSame('2030-09-09 00:00 +00:00', LocalDay::next($utc)->format('Y-m-d H:i P'));
    }

    private static function at(string $time): DateTimeImmutable
    {
        return new DateTimeImmutable($time, new DateTimeZone(self::ZONE));
    }

    private static function format(DateTimeImmutable $time): string
    {
        return $time->format('Y-m-d H:i P');
    }
}
