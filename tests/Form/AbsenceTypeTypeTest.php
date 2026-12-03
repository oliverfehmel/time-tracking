<?php

namespace App\Tests\Form;

use App\Entity\AbsenceType;
use App\Form\AbsenceTypeType;
use App\Tests\Support\DatabaseTestCase;
use Symfony\Component\Form\FormFactoryInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Validator\Constraints\Length;

final class AbsenceTypeTypeTest extends DatabaseTestCase
{
    public function testTextsUpToTheColumnLengthAreSaved(): void
    {
        $type = new AbsenceType();
        $form = $this->form($type);

        // characters, not bytes: the columns are utf8mb4
        $form->submit(['name' => str_repeat('ö', 80), 'keyName' => str_repeat('k', 30)]);

        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        $this->em->persist($type);
        $this->em->flush();
        $this->em->clear();
        self::assertSame(str_repeat('ö', 80), $this->em->find(AbsenceType::class, $type->getId())?->getName());
    }

    public function testLongerTextsAreFieldErrors(): void
    {
        $form = $this->form(new AbsenceType());

        $form->submit(['name' => str_repeat('ö', 81), 'keyName' => str_repeat('k', 31)]);

        foreach (['name', 'keyName'] as $field) {
            self::assertSame(Length::TOO_LONG_ERROR, $form->get($field)->getErrors()[0]?->getCause()?->getCode(), $field);
        }
    }

    private function form(AbsenceType $type): FormInterface
    {
        return $this->service(FormFactoryInterface::class)->create(AbsenceTypeType::class, $type, ['csrf_protection' => false]);
    }
}
