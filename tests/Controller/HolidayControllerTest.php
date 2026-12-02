<?php

namespace App\Tests\Controller;

use App\Entity\Holiday;
use App\Tests\Support\FunctionalTestCase;

final class HolidayControllerTest extends FunctionalTestCase
{
    public function testIndexListsHolidaysByDate(): void
    {
        $this->factory->holiday('2030-12-26', name: 'Second Christmas Day');
        $this->factory->holiday('2030-01-01', name: 'New Year');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays');

        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn($tr) => $tr->text());
        $names = array_values(array_filter(
            array_map(static fn(string $row) => str_contains($row, 'Second Christmas Day') ? 'Second Christmas Day' : (str_contains($row, 'New Year') ? 'New Year' : null), $rows),
        ));
        self::assertSame(['New Year', 'Second Christmas Day'], $names);
    }

    public function testCreateHolidayForUsers(): void
    {
        $anna = $this->factory->user(name: 'Anna');
        $ben  = $this->factory->user(name: 'Ben');
        $this->factory->user(name: 'Not assigned');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/new');
        $form    = $crawler->filter('form[name="holiday"]')->form([
            'holiday[name]' => 'Assumption Day',
            'holiday[date]' => '2030-08-15',
        ]);
        $form['holiday[users]']->select([(string) $anna->getId(), (string) $ben->getId()]);
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/holidays');
        $this->assertFlash('success', 'flash.holiday_created');
        $holiday = $this->em->getRepository(Holiday::class)->findOneBy(['name' => 'Assumption Day']);
        self::assertSame('2030-08-15', $holiday->getDate()->format('Y-m-d'));
        self::assertFalse($holiday->isHalfDay());
        $assigned = array_map(static fn($u) => $u->getName(), $holiday->getUsers()->toArray());
        sort($assigned);
        self::assertSame(['Anna', 'Ben'], $assigned);
    }

    public function testHalfDayIsOnlyOfferedWhenEnabled(): void
    {
        $this->loginAs($this->factory->admin());

        $this->factory->settings(['halfDaysEnabled' => false]);
        $this->client->request('GET', '/admin/holidays/new');
        self::assertSelectorNotExists('input[name="holiday[halfDay]"]');

        $this->factory->settings(['halfDaysEnabled' => true]);
        $crawler = $this->client->request('GET', '/admin/holidays/new');
        $form    = $crawler->filter('form[name="holiday"]')->form([
            'holiday[name]' => 'Christmas Eve',
            'holiday[date]' => '2030-12-24',
        ]);
        $form['holiday[halfDay]']->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/holidays');
        self::assertTrue($this->em->getRepository(Holiday::class)->findOneBy(['name' => 'Christmas Eve'])->isHalfDay());
    }

    public function testEditKeepsHalfDayWhenFeatureIsDisabled(): void
    {
        $holiday = $this->factory->holiday('2030-12-24', halfDay: true, name: 'Christmas Eve');
        $this->factory->settings(['halfDaysEnabled' => false]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/' . $holiday->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="holiday"]')->form(['holiday[name]' => 'Heiligabend']));

        self::assertResponseRedirects('/admin/holidays');
        $this->assertFlash('success', 'flash.holiday_saved');
        $holiday = $this->reload($holiday);
        self::assertSame('Heiligabend', $holiday->getName());
        self::assertTrue($holiday->isHalfDay());
    }

    public function testEditChangesAssignedUsers(): void
    {
        $anna    = $this->factory->user();
        $ben     = $this->factory->user();
        $holiday = $this->factory->holiday('2030-08-15', [$anna]);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/' . $holiday->getId() . '/edit');
        $form    = $crawler->filter('form[name="holiday"]')->form();
        $form['holiday[users]']->select([(string) $ben->getId()]);
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/holidays');
        $users = $this->reload($holiday)->getUsers()->map(static fn($u) => $u->getId())->toArray();
        self::assertSame([$ben->getId()], array_values($users));
    }

    public function testNameAndDateAreRequired(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/new');
        $this->client->submit($crawler->filter('form[name="holiday"]')->form([
            'holiday[name]' => '',
            'holiday[date]' => '',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#holiday_name.is-invalid');
        self::assertSelectorExists('#holiday_date.is-invalid');
        self::assertCount(0, $this->em->getRepository(Holiday::class)->findAll());
    }

    public function testSameHolidayCannotBeCreatedTwice(): void
    {
        $this->factory->holiday('2030-12-24', name: 'Christmas Eve');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/new');
        $this->client->submit($crawler->filter('form[name="holiday"]')->form([
            'holiday[name]' => 'Christmas Eve',
            'holiday[date]' => '2030-12-24',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#holiday_name.is-invalid');
        self::assertCount(1, $this->em->getRepository(Holiday::class)->findBy(['name' => 'Christmas Eve']));
    }

    public function testEditCannotClearTheDate(): void
    {
        $holiday = $this->factory->holiday('2030-12-24');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/holidays/' . $holiday->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="holiday"]')->form(['holiday[date]' => '']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('2030-12-24', $this->reload($holiday)->getDate()->format('Y-m-d'));
    }

    public function testDelete(): void
    {
        $holiday   = $this->factory->holiday('2030-12-24');
        $holidayId = $holiday->getId();
        $this->loginAs($this->factory->admin());

        $action = "/admin/holidays/$holidayId/delete";
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor('/admin/holidays', $action)]);

        self::assertResponseRedirects('/admin/holidays');
        $this->assertFlash('success', 'flash.holiday_deleted');
        $this->em->clear();
        self::assertNull($this->em->find(Holiday::class, $holidayId));
    }

    public function testDeleteWithInvalidCsrfTokenKeepsHoliday(): void
    {
        $holiday = $this->factory->holiday('2030-12-24');
        $this->loginAs($this->factory->admin());

        $this->client->request('POST', '/admin/holidays/' . $holiday->getId() . '/delete', ['_token' => 'invalid']);

        self::assertResponseRedirects('/admin/holidays');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNotNull($this->reload($holiday));
    }
}
