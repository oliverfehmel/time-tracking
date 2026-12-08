<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Entity\CrossYearQuota;
use App\Service\DashboardDataBuilder;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Week and month figures, the running timer and the absence summary of the dashboard, against the database.
 * "Now" is Wednesday 2030-06-12 15:00 (June 2030 starts on a Saturday).
 */
final class DashboardDataBuilderTest extends DatabaseTestCase
{
    use AppTimeZone;

    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2030-06-12 15:00:00');
        $this->factory->settings(['autoPauseAfterSixHours' => 30, 'autoPauseAfterNineHours' => 45]);
    }

    public function testTodayWeekAndMonthFigures(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 480);
        // Previous week (month only): 5 h
        $this->factory->timeEntry($user, '2030-06-07 08:00', '2030-06-07 13:00');
        // Monday: 4 h, no break; Tuesday: exactly 9 h, so the 6-hour break (30 min) applies, not the 9-hour one
        $this->factory->timeEntry($user, '2030-06-10 08:00', '2030-06-10 12:00');
        $this->factory->timeEntry($user, '2030-06-11 08:00', '2030-06-11 17:00');
        // Today: the timer has been running since 13:00, counted until now
        $running = $this->factory->timeEntry($user, '2030-06-12 13:00', null);
        // May does not count
        $this->factory->timeEntry($user, '2030-05-31 08:00', '2030-05-31 10:00');

        $data = $this->builder()->build($user);

        self::assertSame($running->getId(), $data['running']?->getId());
        self::assertSame('2:00', $data['todayWorked']);
        self::assertSame('14:30', $data['weekIst']);   // 4:00 + 8:30 + 2:00
        self::assertSame('19:30', $data['monthIst']);  // week + 5:00
        // Target only up to today: Mon-Wed, and the 8 workdays of June up to today
        self::assertSame('24:00', $data['weekSoll']);
        self::assertSame('64:00', $data['monthSoll']);
    }

    public function testLiveFiguresWhileTheTimerRuns(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 480);
        $this->factory->timeEntry($user, '2030-06-07 08:00', '2030-06-07 13:00');
        $this->factory->timeEntry($user, '2030-06-10 08:00', '2030-06-10 12:00');
        $this->factory->timeEntry($user, '2030-06-11 08:00', '2030-06-11 17:00');
        // Today 6:30 so far, so the 30-minute break already applies: 6:00 net
        $running = $this->factory->timeEntry($user, '2030-06-12 08:30', null);

        $data = $this->builder()->build($user);
        $live = $data['live'];

        self::assertSame('6:00', $data['todayWorked']);
        self::assertSame($running->getId(), $live['entryId']);
        self::assertSame(new DateTimeImmutable('2030-06-12 08:30')->getTimestamp() * 1000, $live['startedAt']);
        self::assertSame(new DateTimeImmutable('2030-06-12 15:00')->getTimestamp() * 1000, $live['renderedAt']);
        self::assertSame(new DateTimeImmutable('2030-06-13 00:00')->getTimestamp() * 1000, $live['dayEndsAt']);
        self::assertSame(6 * 3600 + 1800, $live['todayRawSeconds']);
        self::assertSame([['afterSeconds' => 9 * 3600, 'pauseMinutes' => 45], ['afterSeconds' => 6 * 3600, 'pauseMinutes' => 30]], $live['breakRule']);
        // Without today's 6:00 net: week 4:00 + 8:30, month + 5:00, month balance 17:30 − 64:00
        self::assertSame(12 * 3600 + 1800, $live['weekBaseSeconds']);
        self::assertSame(17 * 3600 + 1800, $live['monthBaseSeconds']);
        self::assertSame(-(46 * 3600 + 1800), $live['monthDeltaBaseSeconds']);
        self::assertSame($data['balanceSeconds'] - 6 * 3600, $live['balanceBaseSeconds']);
    }

    public function testLiveStatus(): void
    {
        $user = $this->factory->user();
        // Yesterday does not count, today's finished entry does: 1:00; then a timer running since 13:00 adds 2:00
        $this->factory->timeEntry($user, '2030-06-11 08:00', '2030-06-11 12:00');
        $this->factory->timeEntry($user, '2030-06-12 08:00', '2030-06-12 09:00');

        $status = $this->builder()->liveStatus($user);
        self::assertNull($status['entryId']);
        self::assertSame(3600, $status['todayRawSeconds']);
        self::assertSame(new DateTimeImmutable('2030-06-12 15:00')->getTimestamp() * 1000, $status['now']);
        self::assertSame([['afterSeconds' => 9 * 3600, 'pauseMinutes' => 45], ['afterSeconds' => 6 * 3600, 'pauseMinutes' => 30]], $status['breakRule']);

        $running = $this->factory->timeEntry($user, '2030-06-12 13:00', null);
        $status  = $this->builder()->liveStatus($user);
        self::assertSame($running->getId(), $status['entryId']);
        self::assertSame(3 * 3600, $status['todayRawSeconds']);
    }

    public function testARunningEntryStartingAheadDoesNotCountYet(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2030-06-12 17:00', null);

        $data = $this->builder()->build($user);

        self::assertSame(0, $data['live']['todayRawSeconds']);
        self::assertSame(new DateTimeImmutable('2030-06-12 17:00')->getTimestamp() * 1000, $data['live']['startedAt']);
        self::assertSame(0, $this->builder()->liveStatus($user)['todayRawSeconds']);
    }

    public function testTodayAndTheMonthEndAndBeginAtMidnightAlsoWhereSummerTimeStartsAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: that day starts at 01:00, the next one at 00:00 again
        self::useAppTimeZone('America/Santiago');
        $zone = new DateTimeZone('America/Santiago');
        self::mockTime(new DateTimeImmutable('2030-09-08 15:00', $zone));
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2030-09-08 14:00', null);
        // Entered in advance for the first half hour of the next day: not today's
        $this->factory->timeEntry($user, '2030-09-09 00:00', '2030-09-09 00:30');
        // The first hour of the month (a normal day): part of the month although today begins at 01:00
        $this->factory->timeEntry($user, '2030-09-01 00:00', '2030-09-01 01:00');

        $live = $this->builder()->build($user)['live'];

        self::assertSame(new DateTimeImmutable('2030-09-09 00:00', $zone)->getTimestamp() * 1000, $live['dayEndsAt']);
        self::assertSame(3600, $live['todayRawSeconds']);
        self::assertSame(3600, $this->builder()->liveStatus($user)['todayRawSeconds']);
        // Month without today: 1 September 1:00 + 9 September 0:30
        self::assertSame(5400, $live['monthBaseSeconds']);
    }

    public function testTheMonthEndsAtMidnightAlsoWhenItsFirstDayBeginsAtOneOClock(): void
    {
        // Asunción skipped 00:00–01:00 on Sunday, 1 October 2023: October began at 01:00, November at 00:00 again
        self::useAppTimeZone('America/Asuncion');
        self::mockTime(new DateTimeImmutable('2023-10-01 15:00', new DateTimeZone('America/Asuncion')));
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2023-10-01 13:00', '2023-10-01 14:00');
        // Entered in advance for the first half hour of November: not October's
        $this->factory->timeEntry($user, '2023-11-01 00:00', '2023-11-01 00:30');

        self::assertSame('1:00', $this->builder()->build($user)['monthIst']);
    }

    public function testTodayCountsTowardsTheLiveBalanceOnlyFromTheBalanceStart(): void
    {
        $startsToday = $this->factory->user();
        $startsToday->setBalanceStartDate(new DateTimeImmutable('2030-06-12'));
        $startsLater = $this->factory->user();
        $startsLater->setBalanceStartDate(new DateTimeImmutable('2030-06-20'));
        $this->factory->save($startsToday);
        $this->factory->save($startsLater);
        $this->factory->timeEntry($startsToday, '2030-06-12 13:00', null);
        $this->factory->timeEntry($startsLater, '2030-06-12 13:00', null);

        $today = $this->builder()->build($startsToday);
        self::assertSame($today['balanceSeconds'] - 2 * 3600, $today['live']['balanceBaseSeconds']);

        // The balance starts later this year: today's work is not part of it, so it does not count along
        $later = $this->builder()->build($startsLater);
        self::assertNotNull($later['balanceSeconds']);
        self::assertNull($later['live']['balanceBaseSeconds']);
    }

    public function testEntriesAcrossMidnightAndMonthBoundaryAreClipped(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 480);
        // 31 May 22:00 - 1 June 02:00: only the 2 h after midnight belong to June (and to no day of this week)
        $this->factory->timeEntry($user, '2030-05-31 22:00', '2030-06-01 02:00');
        // Started yesterday evening, still running: today counts from midnight until now (15 h, 45 min break)
        $this->factory->timeEntry($user, '2030-06-11 22:00', null);

        $data = $this->builder()->build($user);

        self::assertSame('14:15', $data['todayWorked']);
        // Week: Tue 2 h (22:00-24:00) + Wed 14:15
        self::assertSame('16:15', $data['weekIst']);
        // Month: + 2 h on 1 June
        self::assertSame('18:15', $data['monthIst']);
    }

    public function testHolidayAndApprovedAbsenceReduceTheTarget(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 480);
        $this->factory->holiday('2030-06-10', [$user]);
        $this->factory->absenceRequest($user, $this->factory->absenceType(), '2030-06-11', status: AbsenceRequest::STATUS_APPROVED);
        // Pending requests do not reduce the target
        $this->factory->absenceRequest($user, $this->factory->absenceType(), '2030-06-12');

        $data = $this->builder()->build($user);

        self::assertNull($data['running']);
        self::assertNull($data['live']);
        self::assertSame('0:00', $data['todayWorked']);
        self::assertSame('8:00', $data['weekSoll']);
        self::assertSame('48:00', $data['monthSoll']);
    }

    public function testAbsenceSummaryWithQuota(): void
    {
        $user     = $this->factory->user();
        $vacation = $this->factory->absenceType(requiresQuota: true, defaultYearlyQuotaDays: 25, name: 'Vacation');
        $sick     = $this->factory->absenceType(requiresQuota: false, name: 'Sick');
        $this->factory->absenceType(active: false, name: 'Retired type');
        $this->factory->quota($user, $vacation, 2030, 30);
        $this->factory->absenceRequest($user, $vacation, '2030-03-04', '2030-03-08', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($user, $vacation, '2030-07-01', '2030-07-02');
        $this->factory->absenceRequest($user, $vacation, '2030-04-01', status: AbsenceRequest::STATUS_REJECTED);
        $this->factory->absenceRequest($user, $sick, '2030-02-04', status: AbsenceRequest::STATUS_APPROVED);
        // Across New Year: only Tue 1 and Wed 2 January count for 2030
        $this->factory->absenceRequest($user, $vacation, '2029-12-30', '2030-01-02', status: AbsenceRequest::STATUS_APPROVED);
        // Another year and another user do not count
        $this->factory->absenceRequest($user, $vacation, '2029-12-27', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($this->factory->user(), $vacation, '2030-03-11', status: AbsenceRequest::STATUS_APPROVED);

        $summaries = [];
        foreach ($this->builder()->build($user)['absenceSummaries'] as $row) {
            $summaries[$row['type']->getName()] = $row;
        }

        self::assertArrayNotHasKey('Retired type', $summaries);
        self::assertSame(30.0, $summaries['Vacation']['quotaDays'], 'individual quota wins over the type default');
        self::assertSame(7.0, $summaries['Vacation']['approvedDays']);
        self::assertSame(2.0, $summaries['Vacation']['pendingDays']);
        self::assertSame(23.0, $summaries['Vacation']['remainingDays']);
        self::assertNull($summaries['Sick']['quotaDays']);
        self::assertNull($summaries['Sick']['remainingDays']);
        self::assertSame(1.0, $summaries['Sick']['approvedDays']);
    }

    /**
     * Mon 2029-12-31 – Wed 2030-01-02: 1 day of 2029, 2 of 2030.
     *
     * @return iterable<string, array{CrossYearQuota, float}>
     */
    public static function newYearCharges(): iterable
    {
        yield 'per day'    => [CrossYearQuota::PerDay, 2.0];
        yield 'start year' => [CrossYearQuota::StartYear, 0.0];
        yield 'end year'   => [CrossYearQuota::EndYear, 3.0];
    }

    #[DataProvider('newYearCharges')]
    public function testAbsenceOverNewYearCountsAsTheSettingSays(CrossYearQuota $charge, float $in2030): void
    {
        $this->factory->settings(['crossYearQuota' => $charge]);
        $user     = $this->factory->user();
        $vacation = $this->factory->absenceType(requiresQuota: true, defaultYearlyQuotaDays: 25, name: 'Vacation');
        $this->factory->absenceRequest($user, $vacation, '2029-12-31', '2030-01-02', status: AbsenceRequest::STATUS_APPROVED);

        $summary = $this->builder()->build($user)['absenceSummaries'][0];

        self::assertSame($in2030, $summary['approvedDays']);
        self::assertSame(25.0 - $in2030, $summary['remainingDays']);
    }

    public function testDefaultQuotaOfTheTypeWithoutIndividualQuota(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType(requiresQuota: true, defaultYearlyQuotaDays: 25, name: 'Vacation');
        $this->factory->absenceRequest($user, $type, '2030-03-04', status: AbsenceRequest::STATUS_APPROVED);

        $row = $this->summary($this->builder()->build($user), 'Vacation');

        self::assertSame(25.0, $row['quotaDays']);
        self::assertSame(24.0, $row['remainingDays']);
    }

    public function testLastCurrentAndNextAbsence(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType();
        $this->factory->absenceRequest($user, $type, '2030-05-02', status: AbsenceRequest::STATUS_APPROVED);
        $last = $this->factory->absenceRequest($user, $type, '2030-06-03', '2030-06-04', status: AbsenceRequest::STATUS_APPROVED);
        $current = $this->factory->absenceRequest($user, $type, '2030-06-11', '2030-06-13', status: AbsenceRequest::STATUS_APPROVED);
        $next = $this->factory->absenceRequest($user, $type, '2030-07-01', status: AbsenceRequest::STATUS_APPROVED);
        // A later pending request does not push an earlier approved one off the card (pending only wins ties)
        $this->factory->absenceRequest($user, $type, '2030-08-01');
        // Cancelled and rejected requests are not shown
        $this->factory->absenceRequest($user, $type, '2030-06-20', status: AbsenceRequest::STATUS_CANCELLED);
        $this->factory->absenceRequest($user, $type, '2030-06-10', status: AbsenceRequest::STATUS_REJECTED);

        $data = $this->builder()->build($user);

        self::assertSame($last->getId(), $data['lastAbsence']?->getId());
        self::assertSame($current->getId(), $data['currentAbsence']?->getId());
        self::assertSame($next->getId(), $data['nextAbsence']?->getId());
    }

    public function testAbsenceStartingTodayIsTheCurrentOne(): void
    {
        $user  = $this->factory->user();
        $today = $this->factory->absenceRequest($user, $this->factory->absenceType(), '2030-06-12', '2030-06-14', status: AbsenceRequest::STATUS_APPROVED);

        $data = $this->builder()->build($user);

        self::assertSame($today->getId(), $data['currentAbsence']?->getId());
        self::assertNull($data['nextAbsence']);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function halfDayCards(): iterable
    {
        // "Now" is 2030-06-12
        yield 'yesterday: last'   => ['2030-06-11', 'lastAbsence'];
        yield 'today: current'    => ['2030-06-12', 'currentAbsence'];
        yield 'tomorrow: next'    => ['2030-06-13', 'nextAbsence'];
    }

    #[DataProvider('halfDayCards')]
    public function testPendingHalfDayWinsOverAnApprovedOneOnTheSameDay(string $day, string $card): void
    {
        $type = $this->factory->absenceType();
        // Both orders of creation, so the result does not depend on the order the database returns
        foreach ([[AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING], [AbsenceRequest::STATUS_PENDING, AbsenceRequest::STATUS_APPROVED]] as $statuses) {
            $user = $this->factory->user();
            foreach ($statuses as $status) {
                $this->factory->absenceRequest($user, $type, $day, status: $status, halfDay: true);
            }

            self::assertSame(AbsenceRequest::STATUS_PENDING, $this->builder()->build($user)[$card]?->getStatus(), implode(', ', $statuses));
        }
    }

    public function testPendingRequestThatEndsLaterIsTheLastAbsence(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType();
        $this->factory->absenceRequest($user, $type, '2030-06-03', status: AbsenceRequest::STATUS_APPROVED);
        $later = $this->factory->absenceRequest($user, $type, '2030-06-05');

        self::assertSame($later->getId(), $this->builder()->build($user)['lastAbsence']?->getId());
    }

    public function testNoAbsences(): void
    {
        $data = $this->builder()->build($this->factory->user());

        self::assertNull($data['lastAbsence']);
        self::assertNull($data['currentAbsence']);
        self::assertNull($data['nextAbsence']);
    }

    private function builder(): DashboardDataBuilder
    {
        return static::getContainer()->get(DashboardDataBuilder::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(array $data, string $typeName): array
    {
        foreach ($data['absenceSummaries'] as $row) {
            if ($row['type']->getName() === $typeName) {
                return $row;
            }
        }

        self::fail("No summary for $typeName");
    }
}
