<?php

namespace App\Tests\Form;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Form\AbsenceRequestType;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;

final class AbsenceRequestTypeTest extends DatabaseTestCase
{
    public function testOffersOnlyActiveTypesSortedByName(): void
    {
        $this->em->createQuery('UPDATE ' . AbsenceType::class . ' t SET t.isActive = false')->execute();
        $vacation = $this->factory->absenceType(name: 'Vacation');
        $sick     = $this->factory->absenceType(name: 'Sick leave');
        $this->factory->absenceType(active: false, name: 'Archived');

        $view = $this->form(new AbsenceRequest())->createView();

        self::assertSame(['Sick leave', 'Vacation'], $this->choiceLabels($view['type']));
        self::assertSame('general.please_choose', $view['type']->vars['placeholder']);
        self::assertSame([(string) $sick->getId(), (string) $vacation->getId()], array_values(array_map(static fn($c) => $c->value, $view['type']->vars['choices'])));
    }

    public function testInactiveTypeCannotBeSubmitted(): void
    {
        $archived = $this->factory->absenceType(active: false);
        $form     = $this->form(new AbsenceRequest());

        $form->submit(['type' => (string) $archived->getId(), 'startDate' => '2026-11-05', 'endDate' => '2026-11-05']);

        self::assertFalse($form->get('type')->isValid());
    }

    public function testMapsDatesTypeAndComment(): void
    {
        $type    = $this->factory->absenceType();
        $request = new AbsenceRequest();
        $form    = $this->form($request);

        $form->submit(['type' => (string) $type->getId(), 'startDate' => '2026-11-05', 'endDate' => '2026-11-06', 'comment' => 'Family']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame($type, $request->getType());
        self::assertSame('2026-11-05', $request->getStartDate()->format('Y-m-d'));
        self::assertSame('2026-11-06', $request->getEndDate()->format('Y-m-d'));
        self::assertSame('Family', $request->getComment());
        self::assertFalse($request->isHalfDay());
    }

    public function testHalfDayIsOnlyMappedWhenEnabled(): void
    {
        $type = $this->factory->absenceType();
        $this->factory->settings(['halfDaysEnabled' => true]);
        $request = new AbsenceRequest();
        $form    = $this->form($request);

        $form->submit(['type' => (string) $type->getId(), 'startDate' => '2026-11-05', 'endDate' => '2026-11-05', 'halfDay' => '1']);

        self::assertTrue($form->isValid());
        self::assertTrue($request->isHalfDay());

        $this->factory->settings(['halfDaysEnabled' => false]);
        $request = new AbsenceRequest();
        $form    = $this->form($request);
        $form->submit(['type' => (string) $type->getId(), 'startDate' => '2026-11-05', 'endDate' => '2026-11-05', 'halfDay' => '1']);

        self::assertFalse($form->isValid(), 'unknown field');
        self::assertFalse($request->isHalfDay());
    }

    public function testRequiredFieldsAreFieldErrors(): void
    {
        $form = $this->form(new AbsenceRequest());

        $form->submit(['type' => '', 'startDate' => '', 'endDate' => '']);

        self::assertFalse($form->isValid());
        foreach (['type', 'startDate', 'endDate'] as $field) {
            self::assertFalse($form->get($field)->isValid(), $field);
        }
    }

    private function form(AbsenceRequest $request): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create(AbsenceRequestType::class, $request, ['csrf_protection' => false]);
    }

    /**
     * @return string[]
     */
    private function choiceLabels(FormView $field): array
    {
        return array_values(array_map(static fn($choice) => $choice->label, $field->vars['choices']));
    }
}
