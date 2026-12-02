<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Service\AbsenceOverviewBuilder;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;

/**
 * The monthly absence overview of all users, against the database (half days have their own test class).
 */
final class AbsenceOverviewBuilderTest extends DatabaseTestCase
{
    public function testDayHeadersAndNavigation(): void
    {
        $data = $this->build('2030-02');

        self::assertSame(28, $data['daysInMonth']);
        self::assertCount(28, $data['days']);
        // 1 February 2030 is a Friday
        self::assertSame(['day' => 1, 'iso' => '2030-02-01', 'dow' => 5], $data['days'][0]);
        self::assertSame('2030-01-01', $data['prevMonth']->format('Y-m-d'));
        self::assertSame('2030-03-01', $data['nextMonth']->format('Y-m-d'));
    }

    public function testBarsAreClippedToTheMonthAndKeepTheirStatus(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType(key: 'overview_vacation', name: 'Vacation');
        // Starts in May, ends in June
        $spanning = $this->factory->absenceRequest($user, $type, '2030-05-27', '2030-06-04', status: AbsenceRequest::STATUS_APPROVED);
        $pending  = $this->factory->absenceRequest($user, $type, '2030-06-20');
        // Not shown: cancelled, rejected, other months
        $this->factory->absenceRequest($user, $type, '2030-06-10', status: AbsenceRequest::STATUS_CANCELLED);
        $this->factory->absenceRequest($user, $type, '2030-06-11', status: AbsenceRequest::STATUS_REJECTED);
        $this->factory->absenceRequest($user, $type, '2030-07-01', status: AbsenceRequest::STATUS_APPROVED);

        $bars = $this->build('2030-06')['barsByUser'][$user->getId()];

        self::assertCount(2, $bars);
        $byId = array_column($bars, null, 'id');
        self::assertSame(1, $byId[$spanning->getId()]['startDay']);
        self::assertSame(4, $byId[$spanning->getId()]['endDay']);
        self::assertSame(4, $byId[$spanning->getId()]['days']);
        self::assertSame(AbsenceRequest::STATUS_APPROVED, $byId[$spanning->getId()]['status']);
        self::assertSame('Vacation', $byId[$spanning->getId()]['typeName']);
        self::assertSame('overview_vacation', $byId[$spanning->getId()]['typeKey']);
        self::assertSame(AbsenceRequest::STATUS_PENDING, $byId[$pending->getId()]['status']);
        self::assertSame(20, $byId[$pending->getId()]['startDay']);
    }

    public function testEveryUserHasARowEvenWithoutAbsences(): void
    {
        $quiet = $this->factory->user(name: 'Quiet Person');

        $data = $this->build('2030-06');

        self::assertContains($quiet->getId(), array_map(static fn($u) => $u->getId(), $data['users']));
        self::assertSame([], $data['barsByUser'][$quiet->getId()]);
        self::assertSame([], $data['holidayDaysByUser'][$quiet->getId()]);
    }

    public function testHolidaysAreListedPerAssignedUser(): void
    {
        $anna = $this->factory->user();
        $ben  = $this->factory->user();
        $this->factory->holiday('2030-06-10', [$anna, $ben], name: 'Whit Monday');
        $this->factory->holiday('2030-06-20', [$anna], name: 'Corpus Christi');
        $this->factory->holiday('2030-07-01', [$anna], name: 'Next month');

        $holidays = $this->build('2030-06')['holidayDaysByUser'];

        self::assertSame([10 => ['Whit Monday'], 20 => ['Corpus Christi']], $holidays[$anna->getId()]);
        self::assertSame([10 => ['Whit Monday']], $holidays[$ben->getId()]);
    }

    public function testActiveTypesGetDistinctColoursAndLabels(): void
    {
        $types = [];
        for ($i = 0; $i < 3; $i++) {
            $types[] = $this->factory->absenceType();
        }
        $inactive = $this->factory->absenceType(active: false);

        $data = $this->build('2030-06');

        foreach ($types as $type) {
            self::assertArrayHasKey($type->getKeyName(), $data['typeClassMap']);
            self::assertSame($type->getName(), $data['typeLabelMap'][$type->getKeyName()]);
        }
        self::assertArrayNotHasKey($inactive->getKeyName(), $data['typeClassMap']);
        $colours = array_map(static fn($t) => $data['typeClassMap'][$t->getKeyName()], $types);
        self::assertCount(3, array_unique($colours));
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $month): array
    {
        return static::getContainer()->get(AbsenceOverviewBuilder::class)->build(new DateTimeImmutable($month . '-01'));
    }
}
