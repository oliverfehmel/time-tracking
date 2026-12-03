<?php

namespace App\Tests\Service;

use App\Api\Dto\WorkLocationTypeInput;
use App\Entity\WorkLocationType;
use App\Service\DomainRuleViolation;
use App\Service\WorkLocationTypeAdminService;
use App\Tests\Support\DatabaseTestCase;

final class WorkLocationTypeAdminServiceTest extends DatabaseTestCase
{
    public function testMarkingATypeAsDefaultRemovesTheFlagFromTheOthers(): void
    {
        $previous = $this->factory->workLocationType(default: true);
        $type     = $this->factory->workLocationType();

        $input          = WorkLocationTypeInput::fromType($type);
        $input->default = true;
        $this->service(WorkLocationTypeAdminService::class)->update($type, $input);

        $this->em->clear();
        self::assertTrue($this->em->find(WorkLocationType::class, $type->getId())->isDefault());
        self::assertFalse($this->em->find(WorkLocationType::class, $previous->getId())->isDefault());
        self::assertCount(1, $this->em->getRepository(WorkLocationType::class)->findBy(['isDefault' => true]));
    }

    public function testCreateTrimsAndDropsAnEmptyIcon(): void
    {
        $input       = new WorkLocationTypeInput();
        $input->name = ' Customer site ';
        $input->key  = 'customer_site';
        $input->icon = ' ';

        $type = new WorkLocationType();
        $this->service(WorkLocationTypeAdminService::class)->update($type, $input);

        self::assertNotNull($type->getId());
        self::assertSame('Customer site', $type->getName());
        self::assertNull($type->getIcon());
        self::assertTrue($type->isActive());
        self::assertFalse($type->isDefault());
    }

    public function testADuplicateKeyIsReportedAtTheInputField(): void
    {
        $existing    = $this->factory->workLocationType('office_test');
        $input       = new WorkLocationTypeInput();
        $input->name = 'Something else';
        $input->key  = $existing->getKeyName();

        try {
            $this->service(WorkLocationTypeAdminService::class)->update(new WorkLocationType(), $input);
            self::fail('No violation');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('duplicate', $violation->rule);
            self::assertSame('key', $violation->propertyPath);
        }
    }
}
