<?php

namespace App\Tests\Form;

use App\Entity\WorkLocationType;
use App\Form\WorkLocationTypeType;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraints\Length;

final class WorkLocationTypeTypeTest extends DatabaseTestCase
{
    public function testMapsAllFields(): void
    {
        $type = new WorkLocationType();
        $form = $this->form($type);

        $form->submit(['name' => 'Form test location', 'keyName' => 'form_test_location', 'isActive' => '1', 'isDefault' => '1', 'icon' => 'fa-solid fa-house']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('Form test location', $type->getName());
        self::assertSame('form_test_location', $type->getKeyName());
        self::assertTrue($type->isActive());
        self::assertTrue($type->isDefault());
        self::assertSame('fa-solid fa-house', $type->getIcon());
    }

    public function testUncheckedBoxesAndEmptyIconClearTheValues(): void
    {
        $type = $this->factory->workLocationType(default: true, active: true, icon: 'fa-solid fa-building');
        $form = $this->form($type);

        $form->submit(['name' => $type->getName(), 'keyName' => $type->getKeyName(), 'icon' => '']);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertFalse($type->isActive());
        self::assertFalse($type->isDefault());
        self::assertNull($type->getIcon());
    }

    public function testNameAndKeyAreRequired(): void
    {
        $form = $this->form(new WorkLocationType());

        $form->submit(['name' => '', 'keyName' => '   ']);

        self::assertFalse($form->get('name')->isValid());
        self::assertFalse($form->get('keyName')->isValid());
    }

    public function testNameAndKeyMustBeUnique(): void
    {
        $existing = $this->factory->workLocationType(key: 'form_test_office');
        $form     = $this->form(new WorkLocationType());

        $form->submit(['name' => $existing->getName(), 'keyName' => 'form_test_office']);

        self::assertSame('work_location_type.name_taken', $form->get('name')->getErrors()[0]?->getMessageTemplate());
        self::assertSame('work_location_type.key_taken', $form->get('keyName')->getErrors()[0]?->getMessageTemplate());
    }

    public function testTextsUpToTheColumnLengthAreSaved(): void
    {
        $type = new WorkLocationType();
        $form = $this->form($type);

        // characters, not bytes: the columns are utf8mb4
        $form->submit(['name' => str_repeat('ö', 80), 'keyName' => str_repeat('k', 30), 'icon' => str_repeat('€', 100)]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $this->em->persist($type);
        $this->em->flush();
        $this->em->clear();
        self::assertSame(str_repeat('€', 100), $this->em->find(WorkLocationType::class, $type->getId())?->getIcon());
    }

    public function testLongerTextsAreFieldErrors(): void
    {
        $form = $this->form(new WorkLocationType());

        $form->submit(['name' => str_repeat('ö', 81), 'keyName' => str_repeat('k', 31), 'icon' => str_repeat('€', 101)]);

        foreach (['name', 'keyName', 'icon'] as $field) {
            self::assertSame(Length::TOO_LONG_ERROR, $form->get($field)->getErrors()[0]?->getCause()?->getCode(), $field);
        }
    }

    private function form(WorkLocationType $type): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create(WorkLocationTypeType::class, $type, ['csrf_protection' => false]);
    }
}
