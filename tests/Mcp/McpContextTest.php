<?php

namespace App\Tests\Mcp;

use App\Mcp\McpContext;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The loose date/time input of the MCP tools. The server time zone in tests is UTC; "now" is 2026-11-05 18:00.
 */
final class McpContextTest extends DatabaseTestCase
{
    use AppTimeZone;

    private McpContext $context;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 18:00:00');
        $this->context = $this->service(McpContext::class);
    }

    /**
     * @return iterable<string,array{string,string}>
     */
    public static function validTimes(): iterable
    {
        yield 'bare time'              => ['17:15', '2026-11-04 17:15:00'];
        yield 'single-digit hour'      => ['8:05', '2026-11-04 08:05:00'];
        yield 'dot separator'          => ['8.30', '2026-11-04 08:30:00'];
        yield 'date and time'          => ['2026-10-31 23:59', '2026-10-31 23:59:00'];
        yield 'ISO without offset'     => ['2026-10-31T07:00:30', '2026-10-31 07:00:30'];
        yield 'largest offset'         => ['2026-11-05T23:59:00+23:59', '2026-11-05 00:00:00'];
        yield 'smallest offset'        => ['2026-11-05T00:00:00-23:59', '2026-11-05 23:59:00'];
        yield 'RFC 3339 with offset'   => ['2026-11-05T09:30:00+01:00', '2026-11-05 08:30:00'];
        yield 'RFC 3339 Z, fractional' => ['2026-11-05T09:30:00.123Z', '2026-11-05 09:30:00'];
        yield 'surrounding whitespace' => ["  07:45	", '2026-11-04 07:45:00'];
        yield 'midnight'               => ['0:00', '2026-11-04 00:00:00'];
        yield 'last minute of the day' => ['23:59', '2026-11-04 23:59:00'];
        yield 'date, single-digit hour' => ['2026-11-05 7:05', '2026-11-05 07:05:00'];
        yield 'ISO without seconds'    => ['2026-11-05T07:05', '2026-11-05 07:05:00'];
        yield 'leap day'               => ['2028-02-29 12:00', '2028-02-29 12:00:00'];
        yield 'RFC 3339 without seconds' => ['2026-11-05T09:30+01:00', '2026-11-05 08:30:00'];
        yield 'RFC 3339 lowercase z'   => ['2026-11-05t09:30:00z', '2026-11-05 09:30:00'];
        yield 'RFC 3339 across midnight' => ['2026-11-05T00:30:00+02:00', '2026-11-04 22:30:00'];
        yield 'RFC 3339 negative offset' => ['2026-11-04T23:30:00-05:00', '2026-11-05 04:30:00'];
    }

    #[DataProvider('validTimes')]
    public function testParseDateTime(string $input, string $expected): void
    {
        self::assertSame($expected, $this->context->parseDateTime($input, new DateTimeImmutable('2026-11-04'))->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function invalidTimes(): iterable
    {
        yield 'hour 24'          => ['24:00'];
        yield 'minute 60'        => ['10:60'];
        yield 'second 75'        => ['2026-11-05 08:00:75'];
        yield 'impossible date'  => ['2026-02-30 08:00'];
        yield 'words'            => ['half past five'];
        yield 'empty'            => [''];
        yield 'blank'            => ['   '];
        yield 'single-digit minute' => ['7:5'];
        yield 'three-digit hour' => ['100:00'];
        yield 'negative'         => ['-1:00'];
        yield 'twelve-hour clock' => ['5:30 PM'];
        yield 'bare with seconds' => ['08:00:30'];
        yield 'German date'      => ['05.11.2026 08:00'];
        yield 'date only'        => ['2026-11-05'];
        yield 'unpadded date'    => ['2026-11-5 08:00'];
        yield 'no leap day'      => ['2026-02-29 08:00'];
        yield 'offset without colon' => ['2026-11-05T09:30:00+0100'];
        yield 'offset out of range' => ['2026-11-05T09:30:00+25:00'];
        yield 'offset hour 24'   => ['2026-11-05T09:30:00+24:00'];
        yield 'offset minute 60' => ['2026-11-05T09:30:00+23:60'];
        yield 'space and offset' => ['2026-11-05 09:30:00+01:00'];
        yield 'RFC 3339 minute 60' => ['2026-11-05T10:60:00+01:00'];
        // PHP rolls these over (to March 2nd, May 1st, the next day, the next minute) instead of rejecting them
        yield 'RFC 3339 impossible date' => ['2026-02-30T08:00:00Z'];
        yield 'RFC 3339 April 31st' => ['2026-04-31T08:00:00Z'];
        yield 'RFC 3339 hour 24' => ['2026-11-05T24:00:00Z'];
        yield 'RFC 3339 hour 24 and minutes' => ['2026-11-05T24:30:00Z'];
        yield 'RFC 3339 second 60' => ['2026-11-05T10:00:60Z'];
    }

    #[DataProvider('invalidTimes')]
    public function testInvalidTimesAreToolErrors(string $input): void
    {
        $this->expectException(ToolCallException::class);
        $this->context->parseDateTime($input, new DateTimeImmutable('2026-11-04'));
    }

    /**
     * @return iterable<string,array{0: ?string, 1: string, 2?: string}>
     */
    public static function validDates(): iterable
    {
        yield 'null'              => [null, '2026-11-05'];
        yield 'empty'             => ['', '2026-11-05'];
        yield 'blank'             => ["  	", '2026-11-05'];
        yield 'today'             => ['today', '2026-11-05'];
        yield 'TODAY, padded'     => [' TODAY ', '2026-11-05'];
        yield 'yesterday'         => ['Yesterday', '2026-11-04'];
        yield 'date'              => ['2026-12-24', '2026-12-24'];
        yield 'date, padded'      => [' 2026-12-24 ', '2026-12-24'];
        yield 'leap day'          => ['2028-02-29', '2028-02-29'];
        yield 'yesterday on the 1st of a month is in the month before' => ['yesterday', '2026-10-31', '2026-11-01 00:30:00'];
    }

    #[DataProvider('validDates')]
    public function testParseDate(?string $input, string $expected, ?string $now = null): void
    {
        if ($now !== null) {
            self::mockTime($now);
        }

        $day = $this->context->parseDate($input);

        self::assertSame($expected . ' 00:00:00', $day->format('Y-m-d H:i:s'));
    }

    /**
     * @return iterable<string,array{string}>
     */
    public static function invalidDates(): iterable
    {
        yield 'month 13'        => ['2026-13-01'];
        yield 'no leap day'     => ['2026-02-29'];
        yield 'day 31 in April' => ['2026-04-31'];
        yield 'unpadded'        => ['2026-1-5'];
        yield 'German format'   => ['05.11.2026'];
        yield 'US format'       => ['11/05/2026'];
        yield 'with time'       => ['2026-11-05 08:00'];
        yield 'ISO with time'   => ['2026-11-05T08:00:00Z'];
        yield 'tomorrow'        => ['tomorrow'];
        yield 'relative'        => ['-1 day'];
        yield 'German word'     => ['heute'];
        yield 'year only'       => ['2026'];
    }

    #[DataProvider('invalidDates')]
    public function testInvalidDatesAreToolErrorsNamingTheInput(string $input): void
    {
        try {
            $this->context->parseDate($input);
            self::fail(sprintf('"%s" was accepted', $input));
        } catch (ToolCallException $e) {
            self::assertStringContainsString(sprintf('„%s“', trim($input)), $e->getMessage());
        }
    }

    public function testTimesFollowTheCurrentZone(): void
    {
        // McpContext reads the zone of the moment (the caller's or the target user's), so switching it is enough
        self::useAppTimeZone('Europe/Berlin');

        $day = $this->context->parseDate('2026-11-05');
        self::assertSame('Europe/Berlin', $day->getTimezone()->getName());
        self::assertSame('2026-11-05T08:00:00+01:00', $this->context->parseDateTime('08:00', $day)->format(DATE_ATOM));
        self::assertSame('2026-11-05T09:30:00+01:00', $this->context->parseDateTime('2026-11-05T08:30:00Z', $day)->format(DATE_ATOM));
        self::assertSame('2026-03-29T03:30:00+02:00', $this->context->parseDateTime('2026-03-29 03:30', $day)->format(DATE_ATOM), 'after the switch to summer time');
        self::assertSame('2026-03-29T01:59:00+01:00', $this->context->parseDateTime('01:59', new DateTimeImmutable('2026-03-29'))->format(DATE_ATOM), 'before the switch');
        // On the switch back, 02:30 exists twice: the first one counts
        self::assertSame('2026-10-25T02:30:00+02:00', $this->context->parseDateTime('2026-10-25 02:30', $day)->format(DATE_ATOM));

        // Callers that still choose the day compare a time in the gap as the moment the gap begins (01:00 UTC)
        foreach (['02:00', '02:30', '02:59'] as $inGap) {
            self::assertSame('2026-03-29T03:00:00+02:00', $this->context->parseDateTime($inGap, new DateTimeImmutable('2026-03-29'), strict: false)->format(DATE_ATOM), $inGap);
        }

        // Zones whose transitions are listed explicitly (as with the system zoneinfo of many Linux builds), too
        self::useAppTimeZone('Africa/Casablanca');
        $gap = new DateTimeImmutable('2026-03-22');
        self::assertSame('2026-03-22T03:00:00+01:00', $this->context->parseDateTime('02:00', $gap, strict: false)->format(DATE_ATOM));
        self::useAppTimeZone('Europe/Berlin');

        // 02:00 to 02:59 does not exist on the day of the switch to summer time: rejected, not moved to 03:xx
        foreach (['02:30' => new DateTimeImmutable('2026-03-29'), '2026-03-29 02:30' => $day, '2026-03-29T02:00:15' => $day] as $input => $on) {
            try {
                $this->context->parseDateTime($input, $on);
                self::fail($input . ' was accepted');
            } catch (ToolCallException) {
            }
        }
    }

    public function testTimesFromTheLastThreeMinutesMeanNowForUsersWhoMayNotChangePastTimes(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => false]);
        self::assertNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 18:00:00')));
        self::assertNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 17:57:01')));
        self::assertNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 18:00:45')));
        self::assertNotNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 17:57:00')));
        self::assertNotNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 18:01:00')));
        self::assertNull($this->context->earlierTimeOrNull(null));
    }

    public function testUsersWhoMayChangePastTimesGetTheStatedTime(): void
    {
        $this->factory->settings(['usersAreAllowedToChangeTimeEntries' => true]);

        self::assertNotNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 17:58:00')));
        self::assertNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 18:00:00')));
        self::assertNull($this->context->earlierTimeOrNull(new DateTimeImmutable('2026-11-05 18:00:45')), 'slightly ahead still means now');
    }

    public function testIsBareTime(): void
    {
        self::assertTrue(McpContext::isBareTime('6:00'));
        self::assertTrue(McpContext::isBareTime(' 17.15 '));
        self::assertFalse(McpContext::isBareTime('2026-11-05 06:00'));
    }
}
