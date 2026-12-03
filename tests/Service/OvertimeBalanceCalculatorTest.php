<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Entity\Settings;
use App\Entity\User;
use App\Service\BalanceStart;
use App\Service\OvertimeBalanceCalculator;
use App\Service\UserYearReportBuilder;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * Where a year's running balance starts and the balance up to today, against the database. "Now" is Friday,
 * 2030-06-14 18:00; users work 8 h a day and there are no break deductions.
 */
final class OvertimeBalanceCalculatorTest extends DatabaseTestCase
{
    use AppTimeZone;

    private const int HOUR = 3600;

    private OvertimeBalanceCalculator $calc;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2030-06-14 18:00:00');
        $this->calc = self::getContainer()->get(OvertimeBalanceCalculator::class);
        $this->user = $this->factory->user(dailyWorkMinutes: 480);
    }

    public function testTheCurrentBalanceCountsARunningTimerUpToTheGivenMoment(): void
    {
        $settings = $this->settings(carryOver: false);
        $this->factory->timeEntry($this->user, '2030-06-14 16:00', null);

        $byClock = $this->calc->currentBalance($this->user, $settings);
        // A caller that read "now" a little earlier gets the balance of that moment, not of the clock
        self::assertSame($byClock - self::HOUR, $this->calc->currentBalance($this->user, $settings, new DateTimeImmutable('2030-06-14 17:00')));
    }

    public function testWithoutCarryOverEveryYearStartsAtZero(): void
    {
        $settings = $this->settings(carryOver: false);
        $this->user->setBalanceStartDate(new DateTimeImmutable('2029-03-01'));
        $this->user->setOpeningBalanceMinutes(600);
        $this->factory->timeEntry($this->user, '2029-12-27 08:00', '2029-12-27 18:00');

        $this->assertStart('2030-01-01', 0, $this->calc->startOfYear($this->user, 2030, $settings));
        // The year of the balance start (e.g. a new hire) starts on it — with 0, the opening balance needs carry-over
        $start = $this->calc->startOfYear($this->user, 2029, $settings);
        $this->assertStart('2029-03-01', 0, $start);
        self::assertTrue($start->isUserStart);
        self::assertNull($this->calc->startOfYear($this->user, 2028, $settings));
    }

    public function testWithoutCarryOverTheFirstTimeEntryDoesNotMoveTheStart(): void
    {
        $this->factory->timeEntry($this->user, '2030-05-06 08:00', '2030-05-06 16:00');

        $start = $this->calc->startOfYear($this->user, 2030, $this->settings(carryOver: false));
        $this->assertStart('2030-01-01', 0, $start);
        self::assertFalse($start->isUserStart);
    }

    public function testWithoutCarryOverANewHireHasNoDeficitBeforeTheirStart(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2030-06-10'));
        $this->factory->timeEntry($this->user, '2030-06-10 08:00', '2030-06-10 17:00');

        // Soll Mon 10 – Fri 14 June = 40 h, worked 9 h + nothing else
        self::assertSame(9 * self::HOUR - 40 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings(carryOver: false)));
    }

    public function testCarriesOverIstMinusSollSinceTheFirstTimeEntry(): void
    {
        // Mon 24 Dec 2029: 10 h; Soll 24–31 Dec: six workdays (no holidays assigned) = 48 h
        $this->factory->timeEntry($this->user, '2029-12-24 08:00', '2029-12-24 18:00');

        $this->assertStart('2030-01-01', -38 * self::HOUR, $this->calc->startOfYear($this->user, 2030, $this->settings()));
        $this->assertStart('2029-12-24', 0, $this->calc->startOfYear($this->user, 2029, $this->settings()));
        self::assertSame('2029-12-24', $this->calc->balanceStartOf($this->user)?->format('Y-m-d'));
    }

    public function testTheBalanceStartDateAndOpeningBalanceReplaceTheFirstTimeEntry(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2029-12-27'));
        $this->user->setOpeningBalanceMinutes(120);
        $this->factory->timeEntry($this->user, '2029-12-24 08:00', '2029-12-24 18:00'); // before the start: ignored
        $this->factory->timeEntry($this->user, '2029-12-27 08:00', '2029-12-27 17:00');

        // +2 h opening, +9 h worked, Soll 27, 28 and 31 Dec = 24 h
        $this->assertStart('2030-01-01', -13 * self::HOUR, $this->calc->startOfYear($this->user, 2030, $this->settings()));
    }

    public function testTheBalanceCarriesOverAcrossSeveralYearsWithHolidaysAndAbsences(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2028-12-28'));
        // 2028: Thu 28 + Fri 29 Dec — 29 Dec is a half-day holiday: Soll 12 h; worked 13 h
        $this->factory->holiday('2028-12-29', [$this->user], halfDay: true);
        $this->factory->timeEntry($this->user, '2028-12-28 08:00', '2028-12-28 21:00');
        // 2029: approved absence up to Fri 28 Dec, so only Mon 31 Dec has Soll (8 h) — worked 8 h
        $this->factory->absenceRequest($this->user, $this->factory->absenceType(), '2029-01-01', '2029-12-28', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->timeEntry($this->user, '2029-12-31 08:00', '2029-12-31 16:00');

        $this->assertStart('2030-01-01', self::HOUR, $this->calc->startOfYear($this->user, 2030, $this->settings()));
    }

    public function testABalanceStartingInsideTheYearStartsThereWithTheOpeningBalance(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2030-03-02'));
        $this->user->setOpeningBalanceMinutes(-90);

        $this->assertStart('2030-03-02', -90 * 60, $this->calc->startOfYear($this->user, 2030, $this->settings()));
    }

    public function testABalanceStartingAfterTheYearHasNoStartInIt(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2031-01-05'));
        $this->user->setOpeningBalanceMinutes(60);

        self::assertNull($this->calc->startOfYear($this->user, 2030, $this->settings()));
        self::assertNull($this->calc->currentBalance($this->user, $this->settings()));
        $this->assertStart('2031-01-05', self::HOUR, $this->calc->startOfYear($this->user, 2031, $this->settings()));
    }

    public function testWithoutBalanceStartDateAndTimeEntriesTheBalanceStartsTodayWithTheOpeningBalance(): void
    {
        $this->user->setOpeningBalanceMinutes(40 * 60);

        self::assertSame('2030-06-14', $this->calc->balanceStartOf($this->user)->format('Y-m-d'));
        $start = $this->calc->startOfYear($this->user, 2030, $this->settings());
        $this->assertStart('2030-06-14', 40 * self::HOUR, $start);
        self::assertTrue($start->isUserStart);
        self::assertNull($this->calc->startOfYear($this->user, 2029, $this->settings()));
        // Today's Soll already counts, as it will once the first entry of today starts the balance
        self::assertSame(32 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings()));

        $this->factory->timeEntry($this->user, '2030-06-14 08:00', '2030-06-14 16:00');
        self::assertSame(40 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings()), 'no jump with the first entry');
    }

    public function testAFirstTimeEntryEnteredInAdvanceDoesNotMoveTheBalanceStartAhead(): void
    {
        $this->user->setOpeningBalanceMinutes(40 * 60);
        $this->factory->timeEntry($this->user, '2031-01-06 08:00', '2031-01-06 16:00');

        self::assertSame('2030-06-14', $this->calc->balanceStartOf($this->user)->format('Y-m-d'));
        self::assertSame(32 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings()), 'the entry of next year does not count yet');

        $this->factory->timeEntry($this->user, '2030-06-20 08:00', '2030-06-20 16:00');
        self::assertSame('2030-06-14', $this->calc->balanceStartOf($this->user)->format('Y-m-d'));
        self::assertSame(40 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings()));
    }

    public function testWithoutCarryOverTheYearStartsOnTheFirstOfJanuaryWithoutOpeningBalance(): void
    {
        $this->user->setOpeningBalanceMinutes(40 * 60);

        $start = $this->calc->startOfYear($this->user, 2030, $this->settings(false));
        $this->assertStart('2030-01-01', 0, $start);
        self::assertFalse($start->isUserStart);
    }

    public function testTheCurrentBalanceCountsSollUpToTodayAndEveryEntryOfTheYear(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2030-06-10'));
        $this->user->setOpeningBalanceMinutes(30);
        $this->factory->timeEntry($this->user, '2030-06-10 08:00', '2030-06-10 16:00');
        $this->factory->timeEntry($this->user, '2030-06-14 08:00', null); // running: 10 h until now
        $this->factory->timeEntry($this->user, '2030-06-17 08:00', '2030-06-17 16:00'); // entered in advance: counts like in the year view
        $this->factory->timeEntry($this->user, '2031-01-02 08:00', '2031-01-02 16:00'); // next year: not yet

        // Soll Mon 10 – Fri 14 June = 40 h, the following days do not count yet
        self::assertSame(30 * 60 + 26 * self::HOUR - 40 * self::HOUR, $this->calc->currentBalance($this->user, $this->settings()));
    }

    public function testABalanceStartingLaterThisYearIsTheOpeningBalanceUntilThen(): void
    {
        $this->user->setBalanceStartDate(new DateTimeImmutable('2030-09-01'));
        $this->user->setOpeningBalanceMinutes(75);

        self::assertSame(75 * 60, $this->calc->currentBalance($this->user, $this->settings()));
    }

    public function testTheCurrentBalanceIsTheBalanceTheYearReportEndsWith(): void
    {
        $this->factory->holiday('2030-05-01', [$this->user]);
        $this->factory->holiday('2030-05-02', [$this->user], halfDay: true);
        $this->factory->absenceRequest($this->user, $this->factory->absenceType(), '2030-05-06', '2030-05-06', status: AbsenceRequest::STATUS_APPROVED, halfDay: true);
        $this->factory->timeEntry($this->user, '2029-11-05 08:00', '2029-11-05 20:00');
        $this->factory->timeEntry($this->user, '2030-01-02 22:00', '2030-01-03 02:00'); // across midnight
        $this->factory->timeEntry($this->user, '2030-05-02 08:00', '2030-05-02 13:00');
        $this->factory->timeEntry($this->user, '2030-06-14 08:00', null);
        $this->factory->timeEntry($this->user, '2030-06-18 08:00', '2030-06-18 12:00'); // entered in advance

        $builder = self::getContainer()->get(UserYearReportBuilder::class);
        foreach ([false, true] as $carryOver) {
            $settings = $this->settings($carryOver);
            self::assertSame(
                $builder->report($this->user, 2030, $settings)['total']['balanceSeconds'],
                $this->calc->currentBalance($this->user, $settings),
                $carryOver ? 'with carry-over' : 'without carry-over',
            );
        }
    }

    public function testTheCurrentBalanceIsTheYearReportsAlsoWhereSummerTimeStartsAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: that day starts at 01:00, the next one at 00:00 again
        self::useAppTimeZone('America/Santiago');
        self::mockTime(new DateTimeImmutable('2030-12-13 18:00', new \DateTimeZone('America/Santiago')));
        $this->factory->timeEntry($this->user, '2030-09-07 22:00', '2030-09-08 03:00');
        $this->factory->timeEntry($this->user, '2030-09-09 00:00', '2030-09-09 01:00');

        $builder = self::getContainer()->get(UserYearReportBuilder::class);
        foreach ([false, true] as $carryOver) {
            $settings = $this->settings($carryOver);
            $report   = $builder->report($this->user, 2030, $settings);
            self::assertSame($report['total']['balanceSeconds'], $this->calc->currentBalance($this->user, $settings));
            // 22:00–03:00 with the skipped hour is 4 h, plus 1 h: no hour counted twice
            self::assertSame(5 * self::HOUR, $report['total']['istSeconds']);
        }
    }

    public function testTheFirstTimeEntryCountsOnItsLocalDay(): void
    {
        // 23:30 UTC on 31 Dec 2029 is already 1 January in Berlin
        $this->factory->timeEntry($this->user, '2029-12-31 23:30', '2030-01-01 00:30');
        self::useAppTimeZone('Europe/Berlin');

        self::assertSame('2030-01-01', $this->calc->balanceStartOf($this->user)?->format('Y-m-d'));
        $this->assertStart('2030-01-01', 0, $this->calc->startOfYear($this->user, 2030, $this->settings()));
    }

    private function settings(bool $carryOver = true): Settings
    {
        return $this->factory->settings(['overtimeCarryOver' => $carryOver, 'autoPauseAfterSixHours' => 0, 'autoPauseAfterNineHours' => 0]);
    }

    private function assertStart(string $day, int $seconds, ?BalanceStart $start): void
    {
        self::assertNotNull($start);
        self::assertSame($day, $start->day->format('Y-m-d'));
        self::assertSame('00:00', $start->day->format('H:i'));
        self::assertSame($seconds, $start->seconds);
    }
}
