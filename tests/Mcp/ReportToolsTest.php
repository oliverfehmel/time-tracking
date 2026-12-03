<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceRequest;
use App\Entity\ApiToken;
use App\Tests\Support\McpTestCase;

/**
 * get_time_report: worked/target/balance per month and per day. "now" is Thursday 2026-11-05.
 */
final class ReportToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testMonthWithDaysShowsWorkHolidaysAbsencesAndLocation(): void
    {
        $me     = $this->factory->user(dailyWorkMinutes: 480);
        $office = $this->factory->workLocationType('report-office');
        // Mon 2nd: 8 h worked in the office; Tue 3rd: approved half-day absence; Wed 4th: half-day holiday
        $this->factory->timeEntry($me, '2026-11-02 08:00', '2026-11-02 12:00');
        $this->factory->timeEntry($me, '2026-11-02 12:30', '2026-11-02 16:30');
        $this->factory->workLocation($me, '2026-11-02', $office);
        $this->factory->absenceRequest($me, $this->factory->absenceType(name: 'Report Urlaub'), '2026-11-03', status: AbsenceRequest::STATUS_APPROVED, halfDay: true);
        $this->factory->holiday('2026-11-04', [$me], halfDay: true);
        $this->actAs($me);

        $report = $this->callTool('get_time_report', ['month' => 11]);
        $days   = array_column($report['days'], null, 'date');

        self::assertSame($me->getId(), $report['userId']);
        self::assertSame('UTC', $report['timeZone']);
        self::assertCount(30, $report['days']);

        self::assertSame([
            'date'         => '2026-11-02',
            'weekday'      => 'Mon',
            'workday'      => true,
            'firstStart'   => '08:00',
            'lastEnd'      => '16:30',
            'worked'       => '8:00',
            'target'       => '8:00',
            'balance'      => '+0:00',
            'workLocation' => $office->getName(),
        ], $days['2026-11-02']);

        self::assertSame(['type' => 'Report Urlaub', 'days' => 0.5], $days['2026-11-03']['absence']);
        self::assertSame('4:00', $days['2026-11-03']['target']);
        self::assertSame(0.5, $days['2026-11-04']['holiday']);
        self::assertSame('4:00', $days['2026-11-04']['target']);
        self::assertArrayNotHasKey('absence', $days['2026-11-04']);

        // Today counts in full, later days do not count yet; weekends never
        self::assertSame('8:00', $days['2026-11-05']['target']);
        self::assertSame('-8:00', $days['2026-11-05']['balance']);
        self::assertSame('0:00', $days['2026-11-06']['target']);
        self::assertFalse($days['2026-11-07']['workday']);
        self::assertSame('0:00', $days['2026-11-07']['target']);
        self::assertArrayNotHasKey('firstStart', $days['2026-11-05'], 'empty values are left out');

        self::assertSame(['month' => '2026-11', 'worked' => '8:00', 'target' => '24:00', 'balance' => '-16:00', 'runningBalance' => '-1752:00'], $report['months'][10]);
        self::assertSame(['month' => '2026-12', 'worked' => '0:00', 'target' => '0:00', 'balance' => '+0:00', 'runningBalance' => '-1752:00'], $report['months'][11]);
    }

    public function testYearTotalsAddUpTheMonthsAndDaysOnlyComeWithAMonth(): void
    {
        $me = $this->factory->user(dailyWorkMinutes: 240);
        $this->factory->timeEntry($me, '2025-03-03 08:00', '2025-03-03 13:00');
        $this->actAs($me);

        $current = $this->callTool('get_time_report');
        self::assertSame(2026, $current['year'], 'defaults to the current year');
        self::assertArrayNotHasKey('days', $current);

        $past = $this->callTool('get_time_report', ['year' => 2025]);
        self::assertSame(2025, $past['year']);
        self::assertSame(['2025-01', '2025-12'], [$past['months'][0]['month'], $past['months'][11]['month']]);
        self::assertSame('5:00', $past['months'][2]['worked']);
        self::assertSame('5:00', $past['total']['worked']);
        // 2025 has 261 weekdays of 4 hours each
        self::assertSame('1044:00', $past['total']['target']);
        self::assertSame('-1039:00', $past['total']['balance']);
    }

    public function testRunningBalanceStartsOnTheBalanceStartWithCarryOver(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $me = $this->factory->user(dailyWorkMinutes: 480);
        $me->setBalanceStartDate(new \DateTimeImmutable('2026-11-02'));
        $me->setOpeningBalanceMinutes(90);
        $this->factory->save($me);
        $this->factory->timeEntry($me, '2026-11-02 08:00', '2026-11-02 16:00');
        $this->actAs($me);

        $report = $this->callTool('get_time_report');

        // Mon 2 – Thu 5 Nov: +1:30 opening, 8 h worked, Soll 32 h
        self::assertTrue($report['total']['carryOver']);
        self::assertSame('2026-11-02', $report['total']['balanceStart']);
        self::assertSame('+1:30', $report['total']['openingBalance']);
        self::assertTrue($report['total']['balanceStartIsUserStart']);
        self::assertSame('-22:30', $report['total']['runningBalance']);
        self::assertNull($report['months'][9]['runningBalance']);
        self::assertSame('-22:30', $report['months'][10]['runningBalance']);
    }

    public function testNoRunningBalanceBeforeTheBalanceStarts(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $me = $this->factory->user();
        $me->setBalanceStartDate(new \DateTimeImmutable('2027-01-04'));
        $this->factory->save($me);
        $this->actAs($me);

        $report = $this->callTool('get_time_report');

        self::assertNull($report['months'][10]['runningBalance']);
        self::assertNull($report['total']['balanceStart']);
        self::assertNull($report['total']['openingBalance']);
        self::assertNull($report['total']['runningBalance']);
    }

    /**
     * The input schema limits month (1–12) and year (1970–2999); the server rejects other values before the tool runs
     * (the tool's own month check is covered by {@see ToolGuardTest}).
     */
    public function testMonthAndYearOutsideTheSchemaAreInvalidParameters(): void
    {
        $this->actAs($this->factory->user());

        foreach ([['month' => 0], ['month' => 13], ['year' => 1969], ['year' => 3000]] as $arguments) {
            $response = $this->rpc('tools/call', ['name' => 'get_time_report', 'arguments' => $arguments]);

            self::assertSame(-32602, $response['error']['code'] ?? null, json_encode($response));
            self::assertSame('/' . array_key_first($arguments), $response['error']['data']['validation_errors'][0]['pointer']);
        }
    }

    public function testReadOnlyCredentialMayReadTheReport(): void
    {
        $me = $this->factory->user();
        $this->factory->timeEntry($me, '2026-11-04 08:00', '2026-11-04 10:00');
        $this->actAs($me, ApiToken::SCOPE_READ);

        self::assertSame('2:00', $this->callTool('get_time_report', ['month' => 11])['months'][10]['worked']);
    }

    public function testRegularUsersOnlyGetTheirOwnReport(): void
    {
        $other = $this->factory->user();
        $this->actAs($this->factory->user());

        self::assertStringContainsString('Nur Admins', $this->toolError('get_time_report', ['userId' => $other->getId()]));
    }

    public function testAdminsReadAnotherUsersReport(): void
    {
        $other = $this->factory->user(dailyWorkMinutes: 480);
        $other->setTimeZone('Europe/Berlin');
        $this->factory->timeEntry($other, '2026-11-04 07:00', '2026-11-04 09:00'); // 08:00–10:00 in Berlin
        $this->actAs($this->factory->admin());

        $report = $this->callTool('get_time_report', ['month' => 11, 'userId' => $other->getId()]);

        self::assertSame($other->getId(), $report['userId']);
        self::assertSame('Europe/Berlin', $report['timeZone']);
        $day = array_column($report['days'], null, 'date')['2026-11-04'];
        self::assertSame('08:00', $day['firstStart']);
        self::assertSame('2:00', $day['worked']);

        self::assertStringContainsString('Nicht gefunden', $this->toolError('get_time_report', ['userId' => 999999]));
    }
}
