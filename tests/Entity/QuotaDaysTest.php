<?php

namespace App\Tests\Entity;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Quotas are NUMERIC(5,1) columns held as strings; the entities hand out floats (or null for "unlimited").
 */
final class QuotaDaysTest extends DatabaseTestCase
{
    /**
     * @return iterable<string, array{int|float|null, float|null}>
     */
    public static function values(): iterable
    {
        yield 'half day'  => [27.5, 27.5];
        yield 'whole day' => [30, 30.0];
        yield 'zero'      => [0, 0.0];
        yield 'unlimited' => [null, null];
    }

    #[DataProvider('values')]
    public function testQuotaSurvivesTheDatabase(int|float|null $input, ?float $expected): void
    {
        $type  = $this->factory->absenceType();
        $quota = $this->factory->quota($this->factory->user(), $type, 2030, $input);
        self::assertSame($expected, $quota->getQuotaDays());

        $this->em->clear();
        self::assertSame($expected, $this->em->find(AbsenceQuota::class, $quota->getId())->getQuotaDays());
    }

    #[DataProvider('values')]
    public function testDefaultYearlyQuotaSurvivesTheDatabase(int|float|null $input, ?float $expected): void
    {
        $type = $this->factory->absenceType(defaultYearlyQuotaDays: $input);
        self::assertSame($expected, $type->getDefaultYearlyQuotaDays());

        $this->em->clear();
        self::assertSame($expected, $this->em->find(AbsenceType::class, $type->getId())->getDefaultYearlyQuotaDays());
    }

    public function testQuotaHasNoOwnOverLimitSettingByDefault(): void
    {
        $quota = new AbsenceQuota();

        // null = follow the absence type (resolved in AbsenceQuotaService, tested there)
        self::assertNull($quota->isAllowOverLimit());
    }
}
