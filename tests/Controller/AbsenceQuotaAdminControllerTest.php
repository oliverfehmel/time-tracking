<?php

namespace App\Tests\Controller;

use App\Entity\AbsenceQuota;
use App\Tests\Support\FunctionalTestCase;

final class AbsenceQuotaAdminControllerTest extends FunctionalTestCase
{
    public function testIndexListsQuotas(): void
    {
        $user = $this->factory->user(name: 'Quota Holder');
        $this->factory->quota($user, $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/absence-quotas');

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('table', 'Quota Holder');
    }

    public function testFormPagesShowTheTranslatedTitle(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/absence-quotas/new');
        self::assertSelectorTextSame('h1', 'Kontingent anlegen');
        self::assertPageTitleContains('Kontingent anlegen');

        $this->client->request('GET', '/admin/absence-quotas/' . $quota->getId() . '/edit');
        self::assertSelectorTextSame('h1', 'Kontingent bearbeiten');
        self::assertPageTitleContains('Kontingent bearbeiten');
    }

    public function testSetQuota(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType(requiresQuota: true);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-quotas/new');
        $form    = $crawler->filter('form[name="absence_quota"]')->form([
            'absence_quota[year]'      => '2030',
            'absence_quota[quotaDays]' => '28',
        ]);
        $form['absence_quota[user]']->select((string) $user->getId());
        $form['absence_quota[type]']->select((string) $type->getId());
        // Choice values are indices: 0 = by type, 1 = allowed, 2 = blocked
        $form['absence_quota[allowOverLimit]']->select('2');
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/absence-quotas');
        $this->assertFlash('success', 'flash.absence_quota_saved');
        $quota = $this->em->getRepository(AbsenceQuota::class)->findOneBy(['user' => $user, 'type' => $type, 'year' => 2030]);
        self::assertSame(28.0, $quota->getQuotaDays());
        self::assertFalse($quota->isAllowOverLimit());
    }

    public function testEmptyQuotaMeansUnlimitedAndOverLimitFollowsType(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28, allowOverLimit: true);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-quotas/' . $quota->getId() . '/edit');
        $form    = $crawler->filter('form[name="absence_quota"]')->form(['absence_quota[quotaDays]' => '']);
        $form['absence_quota[allowOverLimit]']->select('0');
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/absence-quotas');
        $quota = $this->reload($quota);
        self::assertNull($quota->getQuotaDays());
        self::assertNull($quota->isAllowOverLimit());
    }

    public function testHalfDayQuotaNeedsHalfDaysEnabled(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        $this->factory->settings(['halfDaysEnabled' => false]);
        $this->submitQuotaDays($quota, '27.5');
        self::assertResponseStatusCodeSame(422);
        self::assertSame(28.0, $this->reload($quota)->getQuotaDays());

        $this->factory->settings(['halfDaysEnabled' => true]);
        $this->submitQuotaDays($quota, '27.5');
        self::assertResponseRedirects('/admin/absence-quotas');
        self::assertSame(27.5, $this->reload($quota)->getQuotaDays());
    }

    public function testEmptyYearIsAFieldError(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-quotas/' . $quota->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="absence_quota"]')->form(['absence_quota[year]' => '']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#absence_quota_year.is-invalid');
        self::assertSame(2030, $this->reload($quota)->getYear());
    }

    public function testYearBeyondTheRangeIsAFieldError(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-quotas/' . $quota->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="absence_quota"]')->form(['absence_quota[year]' => '3000000000']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#absence_quota_year.is-invalid');
        self::assertSame(2030, $this->reload($quota)->getYear());
    }

    public function testQuotaMustBeWithinOneYear(): void
    {
        $quota = $this->factory->quota($this->factory->user(), $this->factory->absenceType(), 2030, 28);
        $this->loginAs($this->factory->admin());

        foreach (['-1', '367'] as $days) {
            $this->submitQuotaDays($quota, $days);
            self::assertResponseStatusCodeSame(422, "Quota $days");
        }
        self::assertSame(28.0, $this->reload($quota)->getQuotaDays());
    }

    public function testOnlyOneQuotaPerUserTypeAndYear(): void
    {
        $user = $this->factory->user();
        $type = $this->factory->absenceType();
        $this->factory->quota($user, $type, 2030, 28);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/absence-quotas/new');
        $form    = $crawler->filter('form[name="absence_quota"]')->form([
            'absence_quota[year]'      => '2030',
            'absence_quota[quotaDays]' => '10',
        ]);
        $form['absence_quota[user]']->select((string) $user->getId());
        $form['absence_quota[type]']->select((string) $type->getId());
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#absence_quota_year.is-invalid');
        self::assertCount(1, $this->em->getRepository(AbsenceQuota::class)->findBy(['user' => $user, 'type' => $type]));
    }

    private function submitQuotaDays(AbsenceQuota $quota, string $days): void
    {
        $crawler = $this->client->request('GET', '/admin/absence-quotas/' . $quota->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="absence_quota"]')->form(['absence_quota[quotaDays]' => $days]));
    }
}
