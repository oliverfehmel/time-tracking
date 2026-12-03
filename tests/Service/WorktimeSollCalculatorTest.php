<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\Holiday;
use App\Entity\User;
use App\Repository\AbsenceRequestRepository;
use App\Repository\HolidayRepository;
use App\Service\WorktimeSollCalculator;
use DateTimeImmutable;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

final class WorktimeSollCalculatorTest extends TestCase
{
    private HolidayRepository&Stub $holidayRepo;
    private AbsenceRequestRepository&Stub $absenceRepo;
    private WorktimeSollCalculator $calc;

    protected function setUp(): void
    {
        $this->holidayRepo = $this->createStub(HolidayRepository::class);
        $this->absenceRepo = $this->createStub(AbsenceRequestRepository::class);
        $this->calc        = new WorktimeSollCalculator($this->holidayRepo, $this->absenceRepo);
    }

    private function makeUser(int $dailyMinutes = 480): User
    {
        $user = new User();
        $user->setDailyWorkMinutes($dailyMinutes);
        return $user;
    }

    public function testSoll_fullWorkweekMonFri_fiveWorkdays(): void
    {
        // 2024-01-15 = Monday, 2024-01-22 = Monday (exclusive)
        $from = new DateTimeImmutable('2024-01-15 00:00:00');
        $to   = new DateTimeImmutable('2024-01-22 00:00:00');
        $user = $this->makeUser(480);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        $this->assertSame(5 * 8 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_countsEveryDayAcrossTheSwitchToSummerTimeAtMidnight(): void
    {
        // Santiago skips 00:00–01:00 on Sunday, 8 September 2030: the days after it start at 01:00 when counted on
        // with "+1 day", but they are still counted once each — Mon 2 – Fri 13 Sep, exclusive bounds on midnights
        $zone = new \DateTimeZone('America/Santiago');
        $user = $this->makeUser(480);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        $twoWeeks = $this->calc->sollSecondsForRange($user, new DateTimeImmutable('2030-09-02', $zone), new DateTimeImmutable('2030-09-14', $zone));
        $untilSwitch = $this->calc->sollSecondsForRange($user, new DateTimeImmutable('2030-09-02', $zone), new DateTimeImmutable('2030-09-08', $zone));
        $fromSwitch  = $this->calc->sollSecondsForRange($user, new DateTimeImmutable('2030-09-08', $zone), new DateTimeImmutable('2030-09-10', $zone));

        $this->assertSame(10 * 8 * 3600, $twoWeeks);
        $this->assertSame(5 * 8 * 3600, $untilSwitch);
        $this->assertSame(1 * 8 * 3600, $fromSwitch);
    }

    public function testSoll_startsOnTheUsersBalanceStart(): void
    {
        // Mon 15 – Fri 19 Jan 2024, first working day Wed 17 Jan
        $from = new DateTimeImmutable('2024-01-15 00:00:00');
        $to   = new DateTimeImmutable('2024-01-22 00:00:00');
        $user = $this->makeUser(480);
        $user->setBalanceStartDate(new DateTimeImmutable('2024-01-17'));

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        $this->assertSame(3 * 8 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, new DateTimeImmutable('2024-01-17')), 'ends before the start');
        $this->assertTrue(WorktimeSollCalculator::isBeforeBalanceStart($user, new DateTimeImmutable('2024-01-16 23:59')));
        $this->assertFalse(WorktimeSollCalculator::isBeforeBalanceStart($user, new DateTimeImmutable('2024-01-17')));
        $this->assertFalse(WorktimeSollCalculator::isBeforeBalanceStart($this->makeUser(), new DateTimeImmutable('1970-01-01')));
    }

    public function testSoll_weekendOnlyRange_returnsZero(): void
    {
        // 2024-01-13 = Saturday, 2024-01-15 = Monday (exclusive)
        $from = new DateTimeImmutable('2024-01-13 00:00:00');
        $to   = new DateTimeImmutable('2024-01-15 00:00:00');
        $user = $this->makeUser(480);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_userHolidayExcluded(): void
    {
        // Mon–Fri, one holiday on Wednesday
        $from    = new DateTimeImmutable('2024-01-15 00:00:00'); // Monday
        $to      = new DateTimeImmutable('2024-01-22 00:00:00');
        $user    = $this->makeUser(480);
        $holiday = $this->makeHoliday('2024-01-17'); // Wednesday

        $this->holidayRepo->method('findForUserBetween')->willReturn([$holiday]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        // 5 workdays - 1 holiday = 4 days × 8h
        $this->assertSame(4 * 8 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_approvedAbsenceExcluded(): void
    {
        // Mon–Fri, one approved absence covering Tuesday–Wednesday
        $from    = new DateTimeImmutable('2024-01-15 00:00:00'); // Monday
        $to      = new DateTimeImmutable('2024-01-22 00:00:00');
        $user    = $this->makeUser(480);
        $absence = $this->makeApprovedAbsence('2024-01-16', '2024-01-17'); // Tue + Wed

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        // 5 workdays - 2 absence days = 3 days × 8h
        $this->assertSame(3 * 8 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_holidayAndAbsenceOnSameDay_countedOnce(): void
    {
        $from    = new DateTimeImmutable('2024-01-15 00:00:00'); // Monday
        $to      = new DateTimeImmutable('2024-01-22 00:00:00');
        $user    = $this->makeUser(480);
        $holiday = $this->makeHoliday('2024-01-15'); // Monday is holiday
        $absence = $this->makeApprovedAbsence('2024-01-15', '2024-01-15'); // also absence

        $this->holidayRepo->method('findForUserBetween')->willReturn([$holiday]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        // Monday excluded once, Tue–Fri = 4 days
        $this->assertSame(4 * 8 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_zeroDailyWorkMinutes_returnsZero(): void
    {
        $from = new DateTimeImmutable('2024-01-15');
        $to   = new DateTimeImmutable('2024-01-22');
        $user = $this->makeUser(0);

        // Use mocks (not stubs) to assert the repos are never queried
        $holidayRepo = $this->createMock(HolidayRepository::class);
        $holidayRepo->expects($this->never())->method('findForUserBetween');

        $absenceRepo = $this->createMock(AbsenceRequestRepository::class);
        $absenceRepo->expects($this->never())->method('findApprovedForUserBetween');

        $calc = new WorktimeSollCalculator($holidayRepo, $absenceRepo);

        $this->assertSame(0, $calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_absenceClampedToRange(): void
    {
        // Absence spans beyond the range — all workdays should be excluded
        $from    = new DateTimeImmutable('2024-01-15 00:00:00'); // Monday
        $to      = new DateTimeImmutable('2024-01-22 00:00:00');
        $user    = $this->makeUser(480);
        $absence = $this->makeApprovedAbsence('2024-01-10', '2024-01-30'); // spans whole range

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        // All 5 workdays are within the absence → 0
        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    // --- half days ---

    public function testSoll_halfHoliday_halfDaySoll(): void
    {
        $from = new DateTimeImmutable('2024-12-23 00:00:00'); // Monday
        $to   = new DateTimeImmutable('2024-12-25 00:00:00'); // exclusive → Mon + Tue
        $user = $this->makeUser(480);

        $this->holidayRepo->method('findForUserBetween')->willReturn([$this->makeHoliday('2024-12-24', halfDay: true)]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([]);

        $this->assertSame(12 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_halfDayAbsence_halfDaySoll(): void
    {
        $from    = new DateTimeImmutable('2024-01-15 00:00:00'); // Monday
        $to      = new DateTimeImmutable('2024-01-16 00:00:00');
        $user    = $this->makeUser(480);
        $absence = $this->makeApprovedAbsence('2024-01-15', '2024-01-15')->setHalfDay(true);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        $this->assertSame(4 * 3600, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_halfAbsenceOnHalfHoliday_zeroSoll(): void
    {
        $from    = new DateTimeImmutable('2024-12-24 00:00:00');
        $to      = new DateTimeImmutable('2024-12-25 00:00:00');
        $user    = $this->makeUser(480);
        $absence = $this->makeApprovedAbsence('2024-12-24', '2024-12-24')->setHalfDay(true);

        $this->holidayRepo->method('findForUserBetween')->willReturn([$this->makeHoliday('2024-12-24', halfDay: true)]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_fullAbsenceOnHalfHoliday_zeroSoll(): void
    {
        $from    = new DateTimeImmutable('2024-12-24 00:00:00');
        $to      = new DateTimeImmutable('2024-12-25 00:00:00');
        $user    = $this->makeUser(480);
        $absence = $this->makeApprovedAbsence('2024-12-24', '2024-12-24');

        $this->holidayRepo->method('findForUserBetween')->willReturn([$this->makeHoliday('2024-12-24', halfDay: true)]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_twoHalfAbsencesSameDay_zeroSoll(): void
    {
        $from = new DateTimeImmutable('2024-01-15 00:00:00');
        $to   = new DateTimeImmutable('2024-01-16 00:00:00');
        $user = $this->makeUser(480);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([
            $this->makeApprovedAbsence('2024-01-15', '2024-01-15')->setHalfDay(true),
            $this->makeApprovedAbsence('2024-01-15', '2024-01-15')->setHalfDay(true),
        ]);

        $this->assertSame(0, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    public function testSoll_halfDayWithOddDailyMinutes_isRounded(): void
    {
        $from    = new DateTimeImmutable('2024-01-15 00:00:00');
        $to      = new DateTimeImmutable('2024-01-16 00:00:00');
        $user    = $this->makeUser(451); // 7:31 → half = 3:45:30
        $absence = $this->makeApprovedAbsence('2024-01-15', '2024-01-15')->setHalfDay(true);

        $this->holidayRepo->method('findForUserBetween')->willReturn([]);
        $this->absenceRepo->method('findApprovedForUserBetween')->willReturn([$absence]);

        $this->assertSame(13530, $this->calc->sollSecondsForRange($user, $from, $to));
    }

    // --- Helpers ---

    private function makeHoliday(string $date, bool $halfDay = false): Holiday
    {
        return (new Holiday())
            ->setName('Feiertag')
            ->setDate(new DateTimeImmutable($date))
            ->setHalfDay($halfDay);
    }

    private function makeApprovedAbsence(string $start, string $end): AbsenceRequest
    {
        $type = new AbsenceType();
        $type->setName('Urlaub');
        $type->setKeyName('vacation');

        $absence = new AbsenceRequest();
        $absence->setRequestedBy(new User());
        $absence->setType($type);
        $absence->setStartDate(new DateTimeImmutable($start));
        $absence->setEndDate(new DateTimeImmutable($end));
        $absence->setStatus(AbsenceRequest::STATUS_APPROVED);

        return $absence;
    }
}
