<?php

namespace App\Service;

use App\Entity\Settings;
use App\Entity\User;
use App\Repository\TimeEntryRepository;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\Clock;

/**
 * The overtime balance (Ist − Soll) beyond a single year. Without carry-over (setting) every year starts at 0 — on
 * 1 January, or on the user's balance start date inside the year (e.g. a new hire); with it, a user's balance starts
 * on their balance start date (default: the day of their first time entry, today while there is none or it lies
 * ahead) with their opening balance and runs on across the years. Soll only counts up to today, like everywhere else;
 * Ist counts every entry, also one entered in advance. All days are local days of the current time zone.
 */
final readonly class OvertimeBalanceCalculator
{
    public function __construct(
        private TimeEntryRepository $timeEntryRepo,
        private TimeTrackingCalculator $calc,
        private WorktimeSollCalculator $sollCalc,
        private ClockInterface $clock = new Clock(),
    ) {}

    /**
     * Where the running balance of $year starts: on 1 January — with 0, or with carry-over with the balance carried
     * over from the previous years — or on the user's balance start inside the year: with carry-over with the opening
     * balance, without it with 0 (only a balance start date counts then). Null: the user's balance only starts after
     * this year.
     */
    public function startOfYear(User $user, int $year, Settings $settings): ?BalanceStart
    {
        $carryOver = $settings->isOvertimeCarryOver();
        $yearStart = new DateTimeImmutable(sprintf('%04d-01-01', $year));
        $start     = $carryOver ? $this->balanceStartOf($user) : $this->balanceStartDateOf($user);
        $opening   = $carryOver ? $user->getOpeningBalanceMinutes() * 60 : 0;

        return match (true) {
            $start === null                        => new BalanceStart($yearStart, 0),
            $start >= $yearStart->modify('+1 year') => null,
            $start >= $yearStart                   => new BalanceStart($start, $opening, isUserStart: true),
            !$carryOver                            => new BalanceStart($yearStart, 0),
            default                                => new BalanceStart($yearStart, $opening + $this->deltaSeconds($user, $start, $yearStart, $settings)),
        };
    }

    /**
     * The running balance so far — the balance the year view of the current year ends with: Soll up to today, Ist
     * of the whole year (entries entered in advance count already, like in the year view). Null: the user's balance
     * only starts after this year. $now: the moment a running timer counts up to (default: the clock), so a caller
     * can match figures it computed itself.
     */
    public function currentBalance(User $user, Settings $settings, ?DateTimeImmutable $now = null): ?int
    {
        $now ??= DateTimeImmutable::createFromInterface($this->clock->now());
        $year  = (int) $now->format('Y');
        $start = $this->startOfYear($user, $year, $settings);

        return $start === null
            ? null
            : $start->seconds + $this->deltaSeconds($user, $start->day, new DateTimeImmutable(sprintf('%04d-01-01', $year + 1)), $settings, $now);
    }

    /**
     * First day of the user's balance: the balance start date, else the day of the first time entry — but today while
     * there is none or it lies ahead (entered in advance), so the opening balance shows from the start and does not jump.
     */
    public function balanceStartOf(User $user): DateTimeImmutable
    {
        if (($date = $this->balanceStartDateOf($user)) !== null) {
            return $date;
        }

        // Loaded values keep the zone they were read in: take the local day of the entry
        $first = $this->timeEntryRepo->findFirstForUser($user)?->getStartedAt()->setTimezone(new DateTimeZone(date_default_timezone_get()));
        $first = $first === null ? null : new DateTimeImmutable($first->format('Y-m-d'));

        return $first === null ? $this->today() : min($first, $this->today());
    }

    /** The user's balance start date as a local midnight (the calendar day of the stored DATE), null without one */
    private function balanceStartDateOf(User $user): ?DateTimeImmutable
    {
        $date = $user->getBalanceStartDate();

        return $date === null ? null : new DateTimeImmutable($date->format('Y-m-d'));
    }

    /** Local midnight of today */
    private function today(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->clock->now())->setTime(0, 0);
    }

    /**
     * Ist − Soll of the days [from, to) (local midnights); Soll only up to today.
     */
    private function deltaSeconds(User $user, DateTimeImmutable $from, DateTimeImmutable $to, Settings $settings, ?DateTimeImmutable $now = null): int
    {
        if ($from >= $to) {
            return 0;
        }

        $now    ??= DateTimeImmutable::createFromInterface($this->clock->now());
        $tomorrow = $now->setTime(0, 0)->modify('+1 day');
        // Only start and end, not entities: the range can span the user's whole history
        $entries  = $this->timeEntryRepo->findIntervalsForUserBetween($user, $from, $to);
        $ist      = $this->calc->sumNetSecondsPerDay($entries, $from, $to, $now, $settings);
        $soll     = $from < $tomorrow ? $this->sollCalc->sollSecondsForRange($user, $from, min($to, $tomorrow)) : 0;

        return $ist - $soll;
    }
}
