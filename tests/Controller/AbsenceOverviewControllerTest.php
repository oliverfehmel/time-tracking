<?php

namespace App\Tests\Controller;

use App\Entity\AbsenceRequest;
use App\Tests\Support\FunctionalTestCase;

final class AbsenceOverviewControllerTest extends FunctionalTestCase
{
    public function testShowsApprovedAbsencesOfTheRequestedMonth(): void
    {
        $type = $this->factory->absenceType(name: 'Vacation');
        $this->factory->absenceRequest($this->factory->user(name: 'Away Person'), $type, '2030-06-03', '2030-06-05', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($this->factory->user(name: 'July Person'), $type, '2030-07-01', status: AbsenceRequest::STATUS_APPROVED);
        $this->loginAs($this->factory->user());

        $crawler = $this->client->request('GET', '/absences/overview?month=2030-06');

        self::assertResponseIsSuccessful();
        $bars = $crawler->filter('.absence-bar');
        self::assertCount(1, $bars);
        self::assertStringContainsString('2030-06-03', (string) $bars->outerHtml());
        self::assertStringContainsString('2030-06-05', (string) $bars->outerHtml());
    }

    public function testTooltipShowsTheTranslatedStatus(): void
    {
        $type = $this->factory->absenceType();
        $this->factory->absenceRequest($this->factory->user(), $type, '2030-06-03');
        $this->loginAs($this->factory->user());

        $crawler = $this->client->request('GET', '/absences/overview?month=2030-06');

        $tooltip = $crawler->filter('.absence-bar template.absence-bar__tooltip')->html();
        self::assertStringContainsString('Ausstehend', $tooltip);
        self::assertStringNotContainsString('pending', $tooltip);
    }

    public function testTooltipShowsTypeNameAndCommentAsText(): void
    {
        $type = $this->factory->absenceType(name: '<img src=x onerror=alert(1)>');
        $this->factory->absenceRequest($this->factory->user(), $type, '2030-06-03', comment: '<script>alert(2)</script> & more');
        $this->loginAs($this->factory->user());

        $crawler = $this->client->request('GET', '/absences/overview?month=2030-06');

        $bar = $crawler->filter('.absence-bar');
        self::assertNull($bar->attr('data-absence-tooltip'), 'no HTML in attributes that JavaScript would insert');
        $tooltip = $bar->filter('template.absence-bar__tooltip')->html();
        self::assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $tooltip);
        self::assertStringContainsString('&lt;script&gt;alert(2)&lt;/script&gt; &amp; more', $tooltip);
        self::assertStringNotContainsString('<img', $tooltip);
        self::assertStringNotContainsString('<script', $tooltip);
    }

    public function testInvalidMonthFallsBackToTheCurrentMonth(): void
    {
        self::mockTime('2030-06-15 12:00:00');
        $this->loginAs($this->factory->user());

        foreach (['', 'next-month', '2030-6', '2030-06-01', '2030-13', '2030-00'] as $month) {
            $crawler = $this->client->request('GET', '/absences/overview?month=' . $month);
            self::assertResponseIsSuccessful("month=$month");
            self::assertSame('2030-06', $crawler->filter('input[name="month"]')->attr('value'), "month=$month");
        }
    }

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/absences/overview');

        self::assertResponseRedirects('/login');
    }
}
