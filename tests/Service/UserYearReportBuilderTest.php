<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Entity\User;
use App\Repository\SettingsRepository;
use App\Service\TimeTrackingCalculator;
use App\Service\UserYearReportBuilder;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * Month aggregation and the day rows of the year report, against the database. "Now" is 2030-06-30 (a Sunday),
 * so all days used here lie in the past. Delta capping and work locations have their own test classes.
 */
final class UserYearReportBuilderTest extends DatabaseTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2030-06-30 18:00:00');
        $this->factory->settings(['autoPauseAfterSixHours' => 30, 'autoPauseAfterNineHours' => 45]);
        $this->user = $this->factory->user(dailyWorkMinutes: 480);
    }

    public function testTwelveMonthsWithAllDays(): void
    {
        $months = $this->build();

        self::assertCount(12, $months);
        self::assertSame('2030-01', $months[0]['key']);
        self::assertSame('2030-12', $months[11]['key']);
        self::assertCount(31, $months[0]['days']);
        self::assertCount(28, $months[1]['days']);
        self::assertSame('2030-06-01', $months[5]['days'][0]['date']->format('Y-m-d'));
    }

    public function testMonthSumsTheNetTimeOfItsDays(): void
    {
        // Mon 3 June: 2 entries, 7 h in total -> 30 min break; Tue 4 June: 10 h -> 45 min break
        $this->factory->timeEntry($this->user, '2030-06-03 07:00', '2030-06-03 11:00');
        $this->factory->timeEntry($this->user, '2030-06-03 12:00', '2030-06-03 15:00');
        $this->factory->timeEntry($this->user, '2030-06-04 08:00', '2030-06-04 18:00');
        // Another user's entry does not count
        $this->factory->timeEntry($this->factory->user(), '2030-06-05 08:00', '2030-06-05 16:00');

        $june = $this->build()[5];
        $monday = $this->day($june, '2030-06-03');

        self::assertSame('6:30', $monday['ist']);
        self::assertSame('07:00', $monday['start']->format('H:i'));
        self::assertSame('15:00', $monday['end']->format('H:i'));
        self::assertSame('9:15', $this->day($june, '2030-06-04')['ist']);
        self::assertSame('0:00', $this->day($june, '2030-06-05')['ist']);
        self::assertSame((6 * 60 + 30 + 9 * 60 + 15) * 60, $june['istSeconds']);
        self::assertSame('15:45', $june['ist']);
        self::assertTrue($june['hasWork']);
        self::assertFalse($this->build()[6]['hasWork']);
    }

    public function testMonthTargetAndDelta(): void
    {
        // June 2030: 20 workdays (1 June is a Saturday)
        $this->factory->timeEntry($this->user, '2030-06-03 08:00', '2030-06-03 12:00');

        $june = $this->build()[5];

        self::assertSame(20 * 8 * 3600, $june['sollSeconds']);
        self::assertSame('160:00', $june['soll']);
        self::assertSame(4 * 3600 - 20 * 8 * 3600, $june['deltaSeconds']);
        self::assertSame('-156:00', $june['delta']);
    }

    public function testHolidayAndAbsenceInTheDayRows(): void
    {
        $vacation = $this->factory->absenceType(key: 'vacation_report', name: 'Vacation');
        $this->factory->holiday('2030-06-10', [$this->user], name: 'Whit Monday');
        $this->factory->absenceRequest($this->user, $vacation, '2030-06-11', '2030-06-12', status: AbsenceRequest::STATUS_APPROVED);
        // Pending and rejected requests are not shown as absences
        $this->factory->absenceRequest($this->user, $vacation, '2030-06-13', status: AbsenceRequest::STATUS_PENDING);
        $this->factory->absenceRequest($this->user, $vacation, '2030-06-14', status: AbsenceRequest::STATUS_REJECTED);

        $june = $this->build()[5];

        $holiday = $this->day($june, '2030-06-10');
        self::assertTrue($holiday['holiday']);
        self::assertFalse($holiday['holidayHalf']);
        self::assertSame(0, $holiday['sollSeconds']);
        self::assertSame(0, $holiday['deltaSeconds']);

        $absence = $this->day($june, '2030-06-11');
        self::assertTrue($absence['absence']);
        self::assertSame('Vacation', $absence['absenceTypeName']);
        self::assertSame('vacation_report', $absence['absenceTypeKey']);
        self::assertSame(1.0, $absence['absenceDays']);
        self::assertSame(0, $absence['sollSeconds']);

        foreach (['2030-06-13', '2030-06-14'] as $date) {
            $row = $this->day($june, $date);
            self::assertFalse($row['absence'], $date);
            self::assertSame(8 * 3600, $row['sollSeconds'], $date);
        }

        // 20 workdays minus the holiday and the two vacation days
        self::assertSame(17 * 8 * 3600, $june['sollSeconds']);
    }

    public function testRowClasses(): void
    {
        $this->factory->holiday('2030-06-10', [$this->user]);
        $this->factory->absenceRequest($this->user, $this->factory->absenceType(), '2030-06-11', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->timeEntry($this->user, '2030-06-12 08:00', '2030-06-12 12:00');

        $june = $this->build()[5];

        self::assertSame('tt-day tt-day--workday tt-day--holiday tt-day--empty', $this->day($june, '2030-06-10')['rowClass']);
        self::assertSame('tt-day tt-day--workday tt-day--absence tt-day--empty', $this->day($june, '2030-06-11')['rowClass']);
        self::assertSame('tt-day tt-day--workday', $this->day($june, '2030-06-12')['rowClass']);
        self::assertSame('tt-day tt-day--workday tt-day--empty', $this->day($june, '2030-06-13')['rowClass']);
        self::assertSame('tt-day tt-day--offday tt-day--empty', $this->day($june, '2030-06-15')['rowClass']);
    }

    public function testWeekendWorkCountsWithoutTarget(): void
    {
        $this->factory->timeEntry($this->user, '2030-06-15 10:00', '2030-06-15 12:00');

        $saturday = $this->day($this->build()[5], '2030-06-15');

        self::assertFalse($saturday['isWorkday']);
        self::assertSame(0, $saturday['sollSeconds']);
        self::assertSame(2 * 3600, $saturday['deltaSeconds']);
        self::assertSame('tt-day tt-day--offday', $saturday['rowClass']);
    }

    public function testOnlyCurrentAndPreviousMonthAreEditable(): void
    {
        $months = $this->build();

        self::assertFalse($months[3]['editable']);  // April
        self::assertTrue($months[4]['editable']);   // May
        self::assertTrue($months[5]['editable']);   // June
        self::assertFalse($months[6]['editable']);  // July
    }

    public function testReportTotalsAndRunningBalanceWithoutCarryOver(): void
    {
        $this->factory->timeEntry($this->user, '2029-12-31 08:00', '2029-12-31 19:00'); // previous year: not carried over
        $this->factory->timeEntry($this->user, '2030-01-07 08:00', '2030-01-07 18:00');
        $this->factory->timeEntry($this->user, '2030-03-04 08:00', '2030-03-04 12:00');
        $this->user->setOpeningBalanceMinutes(600); // only used with carry-over

        ['months' => $months, 'total' => $total] = $this->report();

        self::assertSame(array_sum(array_column($months, 'istSeconds')), $total['istSeconds']);
        self::assertSame(array_sum(array_column($months, 'sollSeconds')), $total['sollSeconds']);
        self::assertSame($total['istSeconds'] - $total['sollSeconds'], $total['deltaSeconds']);
        self::assertSame((9 * 60 + 15 + 4 * 60) * 60, $total['istSeconds']);
        self::assertFalse($total['carryOver']);
        self::assertSame('2030-01-01', $total['balanceStart']->format('Y-m-d'));
        self::assertSame(0, $total['openingSeconds']);

        $running = 0;
        foreach ($months as $month) {
            $running += $month['deltaSeconds'];
            self::assertSame($running, $month['balanceSeconds'], $month['key']);
            self::assertSame(self::signed($running), $month['balance']);
        }
        // Soll is capped to today (30 June): the balance does not change after June
        self::assertSame($months[5]['balanceSeconds'], $months[11]['balanceSeconds']);
        self::assertSame($total['deltaSeconds'], $total['balanceSeconds']);
        self::assertSame(self::signed($total['deltaSeconds']), $total['balance']);
        self::assertSame(self::signed($total['deltaSeconds']), $total['sinceStart']['delta']);
    }

    public function testTheRunningBalanceStartsWithTheBalanceCarriedOver(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        // Mon 31 Dec 2029: 11 h - 45 min break = 10:15, Soll 8 h -> +2:15 carried over
        $this->factory->timeEntry($this->user, '2029-12-31 08:00', '2029-12-31 19:00');

        ['months' => $months, 'total' => $total] = $this->report();
        $carried = (2 * 60 + 15) * 60;

        self::assertTrue($total['carryOver']);
        self::assertSame('2030-01-01', $total['balanceStart']->format('Y-m-d'));
        self::assertSame($carried, $total['openingSeconds']);
        self::assertSame('+2:15', $total['opening']);
        self::assertSame($carried + $months[0]['deltaSeconds'], $months[0]['balanceSeconds']);
        self::assertSame($carried + $total['deltaSeconds'], $total['balanceSeconds']);
    }

    public function testABalanceStartingInsideTheYearRunsFromItsStart(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $this->user->setBalanceStartDate(new DateTimeImmutable('2030-03-13'));
        $this->user->setOpeningBalanceMinutes(60);
        $this->factory->timeEntry($this->user, '2030-03-04 08:00', '2030-03-04 12:00'); // before the start
        $this->factory->timeEntry($this->user, '2030-03-13 08:00', '2030-03-13 16:00'); // 8 h - 30 min break

        ['months' => $months, 'total' => $total] = $this->report();

        self::assertNull($months[0]['balanceSeconds']);
        self::assertNull($months[1]['balance']);
        // From Wed 13 March: +1 h opening, +7:30 worked, Soll 13 workdays = 104 h
        self::assertSame((60 + 7 * 60 + 30 - 104 * 60) * 60, $months[2]['balanceSeconds']);
        self::assertSame('-95:30', $months[2]['balance']);
        self::assertSame('2030-03-13', $total['balanceStart']->format('Y-m-d'));
        self::assertSame(3600, $total['openingSeconds']);
        self::assertSame($months[11]['balanceSeconds'], $total['balanceSeconds']);
        // The year's own delta also counts the 4 h worked before the start, but no Soll before it (and no opening balance)
        self::assertSame($total['balanceSeconds'] - 3600 + 4 * 3600, $total['deltaSeconds']);
        self::assertSame(0, $months[1]['sollSeconds']);
        self::assertSame(0, $months[2]['days'][3]['sollSeconds'], 'Mon 4 March, before the start');
        self::assertSame(8 * 3600, $months[2]['days'][12]['sollSeconds'], 'Wed 13 March');
    }

    public function testABalanceStartingAfterTheYearHasNoBalanceInIt(): void
    {
        $this->factory->settings(['overtimeCarryOver' => true]);
        $this->user->setBalanceStartDate(new DateTimeImmutable('2031-02-01'));

        ['months' => $months, 'total' => $total] = $this->report();

        self::assertSame(array_fill(0, 12, null), array_column($months, 'balanceSeconds'));
        self::assertNull($total['balanceStart']);
        self::assertNull($total['openingSeconds']);
        self::assertNull($total['opening']);
        self::assertNull($total['balanceSeconds']);
        self::assertNull($total['balance']);
    }

    /**
     * @return array{months: list<array<string, mixed>>, total: array<string, mixed>}
     */
    private function report(): array
    {
        return static::getContainer()->get(UserYearReportBuilder::class)
            ->report($this->user, 2030, static::getContainer()->get(SettingsRepository::class)->getOrCreate());
    }

    private static function signed(int $seconds): string
    {
        return new TimeTrackingCalculator()->formatSignedSeconds($seconds);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function build(): array
    {
        return static::getContainer()->get(UserYearReportBuilder::class)
            ->build($this->user, 2030, static::getContainer()->get(SettingsRepository::class)->getOrCreate());
    }

    /**
     * @param array<string, mixed> $month
     * @return array<string, mixed>
     */
    private function day(array $month, string $date): array
    {
        foreach ($month['days'] as $day) {
            if ($day['date']->format('Y-m-d') === $date) {
                return $day;
            }
        }

        self::fail("No row for $date");
    }
}
