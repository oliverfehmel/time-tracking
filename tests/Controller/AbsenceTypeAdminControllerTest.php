<?php

namespace App\Tests\Controller;

use App\Entity\AbsenceType;
use App\Tests\Support\FunctionalTestCase;

final class AbsenceTypeAdminControllerTest extends FunctionalTestCase
{
    public function testIndexListsTypes(): void
    {
        $this->factory->absenceType(name: 'Parental leave');
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/absence-types');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Parental leave');
    }

    public function testFormPagesShowTheTranslatedTitle(): void
    {
        $type = $this->factory->absenceType();
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/absence-types/new');
        self::assertSelectorTextSame('h1', 'Abwesenheitstyp anlegen');
        self::assertPageTitleContains('Abwesenheitstyp anlegen');

        $this->client->request('GET', '/admin/absence-types/' . $type->getId() . '/edit');
        self::assertSelectorTextSame('h1', 'Abwesenheitstyp bearbeiten');
        self::assertPageTitleContains('Abwesenheitstyp bearbeiten');
    }

    public function testCreateType(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-types/new');
        $form    = $crawler->filter('form[name="absence_type"]')->form([
            'absence_type[name]'                   => 'Training',
            'absence_type[keyName]'                => 'training',
            'absence_type[defaultYearlyQuotaDays]' => '5',
        ]);
        // New types start active
        self::assertTrue($form['absence_type[isActive]']->hasValue());
        $form['absence_type[requiresApproval]']->tick();
        $form['absence_type[requiresQuota]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/absence-types');
        $this->assertFlash('success', 'flash.absence_type_saved');
        $type = $this->em->getRepository(AbsenceType::class)->findOneBy(['keyName' => 'training']);
        self::assertSame('Training', $type->getName());
        self::assertTrue($type->isActive());
        self::assertTrue($type->requiresApproval());
        self::assertTrue($type->requiresQuota());
        self::assertFalse($type->isAllowOverLimit());
        self::assertSame(5.0, $type->getDefaultYearlyQuotaDays());
    }

    public function testDeactivateType(): void
    {
        $type = $this->factory->absenceType(active: true);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-types/' . $type->getId() . '/edit');
        $form    = $crawler->filter('form[name="absence_type"]')->form();
        $form['absence_type[isActive]']->untick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/absence-types');
        self::assertFalse($this->reload($type)->isActive());
    }

    public function testActivateType(): void
    {
        $type = $this->factory->absenceType(active: false);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-types/' . $type->getId() . '/edit');
        $form    = $crawler->filter('form[name="absence_type"]')->form();
        $form['absence_type[isActive]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/absence-types');
        self::assertTrue($this->reload($type)->isActive());
    }

    public function testHalfDayQuotaNeedsHalfDaysEnabled(): void
    {
        $type = $this->factory->absenceType(defaultYearlyQuotaDays: 30);
        $this->loginAs($this->factory->admin());

        $this->factory->settings(['halfDaysEnabled' => false]);
        $this->submitDefaultQuota($type, '27.5');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(30.0, $this->reload($type)->getDefaultYearlyQuotaDays());

        $this->factory->settings(['halfDaysEnabled' => true]);
        $this->submitDefaultQuota($type, '27.5');
        self::assertResponseRedirects('/admin/absence-types');
        self::assertSame(27.5, $this->reload($type)->getDefaultYearlyQuotaDays());
    }

    public function testEmptyDefaultQuotaMeansUnlimited(): void
    {
        $type = $this->factory->absenceType(defaultYearlyQuotaDays: 30);
        $this->loginAs($this->factory->admin());

        $this->submitDefaultQuota($type, '');

        self::assertResponseRedirects('/admin/absence-types');
        self::assertNull($this->reload($type)->getDefaultYearlyQuotaDays());
    }

    public function testNameAndKeyAreRequired(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-types/new');
        $this->client->submit($crawler->filter('form[name="absence_type"]')->form([
            'absence_type[name]'    => '',
            'absence_type[keyName]' => '',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#absence_type_name.is-invalid');
        self::assertSelectorExists('#absence_type_keyName.is-invalid');
    }

    public function testNameAndKeyMustBeUnique(): void
    {
        $this->factory->absenceType(key: 'vacation', name: 'Vacation');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-types/new');
        $this->client->submit($crawler->filter('form[name="absence_type"]')->form([
            'absence_type[name]'    => 'Vacation',
            'absence_type[keyName]' => 'vacation',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#absence_type_name.is-invalid');
        self::assertSelectorExists('#absence_type_keyName.is-invalid');
        self::assertCount(1, $this->em->getRepository(AbsenceType::class)->findBy(['keyName' => 'vacation']));
    }

    private function submitDefaultQuota(AbsenceType $type, string $days): void
    {
        $crawler = $this->client->request('GET', '/admin/absence-types/' . $type->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="absence_type"]')->form([
            'absence_type[defaultYearlyQuotaDays]' => $days,
        ]));
    }
}
