<?php

namespace App\Tests\Form;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Form\AbsenceQuotaType;
use App\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;

/**
 * Quota steps by the half-day setting are covered by {@see HalfDayFormFieldsTest}; this covers the mapping, the
 * over-limit tri-state and the rules that need the database.
 */
final class AbsenceQuotaTypeTest extends DatabaseTestCase
{
    private User $user;
    private AbsenceType $type;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->factory->user();
        $this->type = $this->factory->absenceType();
    }

    /**
     * @return iterable<string, array{string, ?bool}>
     */
    public static function overLimitProvider(): iterable
    {
        yield 'as the type says' => ['0', null];
        yield 'allowed'          => ['1', true];
        yield 'blocked'          => ['2', false];
    }

    #[DataProvider('overLimitProvider')]
    public function testMapsTheQuotaAndTheOverLimitChoice(string $choice, ?bool $expected): void
    {
        $quota = new AbsenceQuota();
        $form  = $this->form($quota);

        $form->submit($this->valid(['allowOverLimit' => $choice]));

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame($this->user, $quota->getUser());
        self::assertSame($this->type, $quota->getType());
        self::assertSame(2026, $quota->getYear());
        self::assertSame(30.0, $quota->getQuotaDays());
        self::assertSame($expected, $quota->isAllowOverLimit());
    }

    public function testEmptyQuotaMeansUnlimited(): void
    {
        $quota = new AbsenceQuota();
        $form  = $this->form($quota);

        $form->submit($this->valid(['quotaDays' => '']));

        self::assertTrue($form->isValid());
        self::assertNull($quota->getQuotaDays());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function requiredFieldProvider(): iterable
    {
        foreach (['user', 'type', 'year'] as $field) {
            yield sprintf('new quota, %s', $field)      => [$field, false];
            yield sprintf('existing quota, %s', $field) => [$field, true];
        }
    }

    #[DataProvider('requiredFieldProvider')]
    public function testRequiredFieldIsAFieldError(string $field, bool $existing): void
    {
        $quota = $existing ? $this->factory->quota($this->user, $this->type, 2025, 20.0) : new AbsenceQuota();
        $form  = $this->form($quota);

        $form->submit($this->valid([$field => '']));

        self::assertFalse($form->isValid());
        self::assertNotCount(0, $form->get($field)->getErrors(), $field);
        if ($existing) {
            $kept = ['user' => $this->user, 'type' => $this->type, 'year' => 2025][$field];
            self::assertSame($kept, ['user' => $quota->getUser(), 'type' => $quota->getType(), 'year' => $quota->getYear()][$field], 'left unchanged');
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function yearProvider(): iterable
    {
        yield 'first year'        => ['1970', true];
        yield 'last year'         => ['2999', true];
        yield 'before the range'  => ['1969', false];
        yield 'after the range'   => ['3000', false];
        yield 'beyond INT'        => ['3000000000', false];
    }

    #[DataProvider('yearProvider')]
    public function testYearIsWithinTheRangeTheApiAccepts(string $year, bool $valid): void
    {
        $form = $this->form(new AbsenceQuota());

        $form->submit($this->valid(['year' => $year]));

        self::assertSame($valid, $form->get('year')->isValid(), (string) $form->get('year')->getErrors());
    }

    public function testOnlyOneQuotaPerUserTypeAndYear(): void
    {
        $this->factory->quota($this->user, $this->type, 2026, 25.0);
        $form = $this->form(new AbsenceQuota());

        $form->submit($this->valid());

        self::assertFalse($form->isValid());
        self::assertSame('absence.quota.duplicate', $form->get('year')->getErrors()[0]->getMessageTemplate());
    }

    public function testUsersAreListedByEmail(): void
    {
        $choices = $this->form(new AbsenceQuota())->createView()['user']->vars['choices'];

        self::assertContains($this->user->getEmail(), array_map(static fn($c) => $c->label, $choices));
    }

    private function form(AbsenceQuota $quota): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create(AbsenceQuotaType::class, $quota, ['csrf_protection' => false]);
    }

    /**
     * @param array<string,string> $override
     * @return array<string,string>
     */
    private function valid(array $override = []): array
    {
        return $override + [
            'user'           => (string) $this->user->getId(),
            'type'           => (string) $this->type->getId(),
            'year'           => '2026',
            'quotaDays'      => '30',
            'allowOverLimit' => '',
        ];
    }
}
