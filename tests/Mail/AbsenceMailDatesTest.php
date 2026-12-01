<?php

namespace App\Tests\Mail;

use App\Entity\AbsenceRequest;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use DateTimeZone;
use Twig\Environment;
use Twig\Extension\CoreExtension;

/**
 * Mails are rendered by the Messenger worker in the organisation zone, but the request's calendar days carry the zone
 * of the user who created it — they must be printed as they are, not converted.
 */
final class AbsenceMailDatesTest extends DatabaseTestCase
{
    public function testCalendarDaysAreNotShiftedIntoTheWorkersZone(): void
    {
        $user    = $this->factory->user();
        $absence = $this->factory->absenceRequest($user, $this->factory->absenceType(), '2026-12-24', '2026-12-31');
        $absence->setStartDate(new DateTimeImmutable('2026-12-24', new DateTimeZone('Asia/Tokyo')));
        $absence->setEndDate(new DateTimeImmutable('2026-12-31', new DateTimeZone('Asia/Tokyo')));

        $twig = $this->service(Environment::class);
        $twig->getExtension(CoreExtension::class)->setTimezone('Europe/Berlin');

        foreach (['created', 'approved', 'rejected'] as $template) {
            $html = $twig->render(sprintf('emails/absence_request_%s.html.twig', $template), $this->context($absence));
            self::assertStringContainsString('24.12.2026 - 31.12.2026', $html, $template);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function context(AbsenceRequest $absence): array
    {
        return ['absence' => $absence, 'user' => $absence->getRequestedBy(), 'days' => 5.0, 'year' => 2026, 'overviewUrl' => 'https://example.org'];
    }
}
