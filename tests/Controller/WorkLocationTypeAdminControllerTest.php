<?php

namespace App\Tests\Controller;

use App\Entity\WorkLocationType;
use App\Tests\Support\FunctionalTestCase;

final class WorkLocationTypeAdminControllerTest extends FunctionalTestCase
{
    public function testIndexListsTypes(): void
    {
        $type = $this->factory->workLocationType(icon: 'fa-solid fa-house');
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/work-location-types');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', $type->getName());
    }

    public function testFormPagesShowTheTranslatedTitle(): void
    {
        $type = $this->factory->workLocationType();
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/work-location-types/new');
        self::assertSelectorTextSame('h1', 'Arbeitsort-Typ anlegen');
        self::assertPageTitleContains('Arbeitsort-Typ anlegen');

        $this->client->request('GET', '/admin/work-location-types/' . $type->getId() . '/edit');
        self::assertSelectorTextSame('h1', 'Arbeitsort-Typ bearbeiten');
        self::assertPageTitleContains('Arbeitsort-Typ bearbeiten');
    }

    public function testCreateTypeWithIcon(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/new');
        $form    = $crawler->filter('form[name="work_location_type"]')->form([
            'work_location_type[name]'    => 'Customer site',
            'work_location_type[keyName]' => 'customer',
            'work_location_type[icon]'    => 'fa-solid fa-handshake',
        ]);
        self::assertTrue($form['work_location_type[isActive]']->hasValue(), 'New types start active');
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/work-location-types');
        $this->assertFlash('success', 'flash.work_location_type_saved');
        $type = $this->em->getRepository(WorkLocationType::class)->findOneBy(['keyName' => 'customer']);
        self::assertSame('Customer site', $type->getName());
        self::assertSame('fa-solid fa-handshake', $type->getIcon());
        self::assertTrue($type->isActive());
        self::assertFalse($type->isDefault());
    }

    public function testMarkingATypeAsDefaultUnmarksThePreviousDefault(): void
    {
        $office = $this->factory->workLocationType(default: true);
        $home   = $this->factory->workLocationType();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/' . $home->getId() . '/edit');
        $form    = $crawler->filter('form[name="work_location_type"]')->form();
        $form['work_location_type[isDefault]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/work-location-types');
        self::assertTrue($this->reload($home)->isDefault());
        self::assertFalse($this->reload($office)->isDefault());
        self::assertCount(1, $this->em->getRepository(WorkLocationType::class)->findBy(['isDefault' => true]));
    }

    public function testSavingTheDefaultTypeKeepsIt(): void
    {
        $office = $this->factory->workLocationType(default: true);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/' . $office->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="work_location_type"]')->form(['work_location_type[name]' => 'Head office']));

        self::assertResponseRedirects('/admin/work-location-types');
        $office = $this->reload($office);
        self::assertSame('Head office', $office->getName());
        self::assertTrue($office->isDefault());
    }

    public function testDeactivateTypeAndClearIcon(): void
    {
        $type = $this->factory->workLocationType(icon: 'fa-solid fa-plane');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/' . $type->getId() . '/edit');
        $form    = $crawler->filter('form[name="work_location_type"]')->form(['work_location_type[icon]' => '']);
        $form['work_location_type[isActive]']->untick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/work-location-types');
        $type = $this->reload($type);
        self::assertFalse($type->isActive());
        self::assertNull($type->getIcon());
    }

    public function testNameAndKeyAreRequired(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/new');
        $this->client->submit($crawler->filter('form[name="work_location_type"]')->form([
            'work_location_type[name]'    => '',
            'work_location_type[keyName]' => '',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#work_location_type_name.is-invalid');
        self::assertSelectorExists('#work_location_type_keyName.is-invalid');
    }

    public function testNameAndKeyMustBeUnique(): void
    {
        $existing = $this->factory->workLocationType(key: 'customer_site');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/work-location-types/new');
        $this->client->submit($crawler->filter('form[name="work_location_type"]')->form([
            'work_location_type[name]'    => $existing->getName(),
            'work_location_type[keyName]' => 'customer_site',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#work_location_type_name.is-invalid');
        self::assertSelectorExists('#work_location_type_keyName.is-invalid');
        self::assertCount(1, $this->em->getRepository(WorkLocationType::class)->findBy(['keyName' => 'customer_site']));
    }
}
