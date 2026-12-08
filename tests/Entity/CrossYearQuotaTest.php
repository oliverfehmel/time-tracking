<?php

namespace App\Tests\Entity;

use App\Entity\CrossYearQuota;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class CrossYearQuotaTest extends TestCase
{
    public function testPerDayChargesEveryYearWithItsDays(): void
    {
        $charge = CrossYearQuota::PerDay;

        self::assertSame([2024, 2025], $charge->years(self::day('2024-12-30'), self::day('2025-01-03')));
        self::assertSame(['2024-12-30', '2024-12-31'], self::range($charge, '2024-12-30', '2025-01-03', 2024));
        self::assertSame(['2025-01-01', '2025-01-03'], self::range($charge, '2024-12-30', '2025-01-03', 2025));
        self::assertNull(self::range($charge, '2024-12-30', '2025-01-03', 2023));
        self::assertNull(self::range($charge, '2024-12-30', '2025-01-03', 2026));
    }

    public function testPerDayOverSeveralYears(): void
    {
        $charge = CrossYearQuota::PerDay;

        self::assertSame([2024, 2025, 2026], $charge->years(self::day('2024-12-30'), self::day('2026-01-02')));
        self::assertSame(['2025-01-01', '2025-12-31'], self::range($charge, '2024-12-30', '2026-01-02', 2025));
    }

    public function testStartYearChargesTheWholeAbsenceToItsStartYear(): void
    {
        $charge = CrossYearQuota::StartYear;

        self::assertSame([2024], $charge->years(self::day('2024-12-30'), self::day('2025-01-03')));
        self::assertSame(['2024-12-30', '2025-01-03'], self::range($charge, '2024-12-30', '2025-01-03', 2024));
        self::assertNull(self::range($charge, '2024-12-30', '2025-01-03', 2025));
    }

    public function testEndYearChargesTheWholeAbsenceToItsEndYear(): void
    {
        $charge = CrossYearQuota::EndYear;

        self::assertSame([2025], $charge->years(self::day('2024-12-30'), self::day('2025-01-03')));
        self::assertNull(self::range($charge, '2024-12-30', '2025-01-03', 2024));
        self::assertSame(['2024-12-30', '2025-01-03'], self::range($charge, '2024-12-30', '2025-01-03', 2025));
    }

    public function testAbsenceWithinOneYearIsTheSameForEverySetting(): void
    {
        foreach (CrossYearQuota::cases() as $charge) {
            self::assertSame([2025], $charge->years(self::day('2025-03-03'), self::day('2025-03-07')), $charge->name);
            self::assertSame(['2025-03-03', '2025-03-07'], self::range($charge, '2025-03-03', '2025-03-07', 2025), $charge->name);
            self::assertNull(self::range($charge, '2025-03-03', '2025-03-07', 2024), $charge->name);
        }
    }

    public function testEndBeforeStartChargesNothing(): void
    {
        self::assertSame([], CrossYearQuota::PerDay->years(self::day('2025-01-03'), self::day('2024-12-30')));
        foreach (CrossYearQuota::cases() as $charge) {
            self::assertNull(self::range($charge, '2025-01-03', '2024-12-30', 2024), $charge->name);
            self::assertNull(self::range($charge, '2025-01-03', '2024-12-30', 2025), $charge->name);
        }
    }

    public function testLabel(): void
    {
        self::assertSame('settings.cross_year_quota.start_year', CrossYearQuota::StartYear->label());
    }

    private static function day(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date);
    }

    /**
     * @return array{string, string}|null
     */
    private static function range(CrossYearQuota $charge, string $start, string $end, int $year): ?array
    {
        $range = $charge->rangeInYear(self::day($start), self::day($end), $year);

        return $range === null ? null : [$range[0]->format('Y-m-d'), $range[1]->format('Y-m-d')];
    }
}
