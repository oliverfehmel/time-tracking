<?php

namespace App\Tests\Mcp;

use App\Mcp\McpContext;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use Mcp\Exception\ToolCallException;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The loose date/time input of the MCP tools. The server time zone in tests is UTC; "now" is 2026-11-05 18:00.
 */
final class McpContextTest extends DatabaseTestCase
{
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
        yield 'RFC 3339 with offset'   => ['2026-11-05T09:30:00+01:00', '2026-11-05 08:30:00'];
        yield 'RFC 3339 Z, fractional' => ['2026-11-05T09:30:00.123Z', '2026-11-05 09:30:00'];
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
    }

    #[DataProvider('invalidTimes')]
    public function testInvalidTimesAreToolErrors(string $input): void
    {
        $this->expectException(ToolCallException::class);
        $this->context->parseDateTime($input, new DateTimeImmutable('2026-11-04'));
    }

    public function testParseDate(): void
    {
        self::assertSame('2026-11-05', $this->context->parseDate(null)->format('Y-m-d'));
        self::assertSame('2026-11-05', $this->context->parseDate('today')->format('Y-m-d'));
        self::assertSame('2026-11-04', $this->context->parseDate('Yesterday')->format('Y-m-d'));
        self::assertSame('2026-12-24', $this->context->parseDate('2026-12-24')->format('Y-m-d'));

        $this->expectException(ToolCallException::class);
        $this->context->parseDate('2026-13-01');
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
