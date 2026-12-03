<?php

namespace App\Tests\Service;

use App\Entity\AbsenceRequest;
use App\Entity\User;
use App\Service\AbsenceDayCalculator;
use App\Service\AbsenceNotifier;
use App\Tests\Support\DatabaseTestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class AbsenceNotifierTest extends DatabaseTestCase
{
    public function testApprovalMailGoesToTheRequester(): void
    {
        $request = $this->request($this->factory->user(email: 'anna@example.test', name: 'Anna Adler'), '2030-03-04', '2030-03-08');

        self::assertTrue($this->notifier()->sendDecision($request, approved: true));

        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame('anna@example.test', $email->getTo()[0]->getAddress());
        self::assertSame('Anna Adler', $email->getTo()[0]->getName());
        self::assertSame(static::getContainer()->getParameter('app.mail_from'), $email->getFrom()[0]->getAddress());
        self::assertSame($this->trans('email.absence_approved.subject', ['range' => '04.03.2030 - 08.03.2030']), $email->getSubject());
        // The template is rendered when the mail is queued: approval text, Mon-Fri = 5 days, link to the year
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString($this->trans('email.absence_approved.title', []), $html);
        self::assertMatchesRegularExpression('#>\s*5\s*<#', $html);
        self::assertStringContainsString('/absence/2030"', $html);
    }

    public function testRejectionMailUsesTheRejectionTemplate(): void
    {
        $request = $this->request($this->factory->user(), '2030-03-04');

        self::assertTrue($this->notifier()->sendDecision($request, approved: false));

        $email = self::getMailerMessage();
        self::assertSame($this->trans('email.absence_rejected.subject', ['range' => '04.03.2030 - 04.03.2030']), $email->getSubject());
        self::assertStringContainsString($this->trans('email.absence_rejected.title', []), (string) $email->getHtmlBody());
    }

    public function testRequesterWithoutNameIsAddressedByEmail(): void
    {
        $user = $this->factory->user(email: 'nameless@example.test');
        $user->setName('');
        $request = $this->request($user, '2030-03-04');

        $this->notifier()->sendDecision($request, approved: true);

        self::assertSame('nameless@example.test', self::getMailerMessage()->getTo()[0]->getName());
    }

    public function testNoDecisionMailWithoutRecipientAddress(): void
    {
        $user = $this->factory->user();
        $user->setEmail('');
        $request = $this->request($user, '2030-03-04');

        self::assertFalse($this->notifier()->sendDecision($request, approved: true));
        self::assertQueuedEmailCount(0);
    }

    public function testNewRequestIsSentToAllAdmins(): void
    {
        $request = $this->request($this->factory->user(name: 'Ben Berg'), '2030-03-04', '2030-03-05', halfDay: false);

        self::assertTrue($this->notifier()->sendCreatedNotification($request, ['boss@example.test', 'hr@example.test'], 2030));

        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertSame(['boss@example.test', 'hr@example.test'], array_map(static fn($a) => $a->getAddress(), $email->getTo()));
        self::assertSame(
            $this->trans('email.absence_created.subject', ['user' => 'Ben Berg', 'start' => '04.03.2030', 'end' => '05.03.2030']),
            $email->getSubject(),
        );
        $html = (string) $email->getHtmlBody();
        self::assertStringContainsString($this->trans('email.absence_created.title', []), $html);
        self::assertStringContainsString('/admin/absence/approvals"', $html);
        // The status is translated (test locale: German), not the raw value
        self::assertStringContainsString('>Ausstehend<', $html);
        self::assertStringNotContainsString('>pending<', $html);
        self::assertStringNotContainsString('>Pending<', $html);
    }

    public function testNoAdminsNoMail(): void
    {
        $request = $this->request($this->factory->user(), '2030-03-04');

        self::assertFalse($this->notifier()->sendCreatedNotification($request, [], 2030));
        self::assertQueuedEmailCount(0);
    }

    public function testTransportErrorIsLoggedAndReported(): void
    {
        $request = $this->request($this->factory->user(), '2030-03-04');
        $mailer  = $this->createStub(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('SMTP down'));
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::exactly(2))->method('error');

        $notifier = new AbsenceNotifier(
            $mailer,
            $logger,
            static::getContainer()->get(AbsenceDayCalculator::class),
            static::getContainer()->get(UrlGeneratorInterface::class),
            static::getContainer()->get(TranslatorInterface::class),
            'noreply@example.test',
            'de',
        );

        self::assertFalse($notifier->sendDecision($request, approved: true));
        self::assertFalse($notifier->sendCreatedNotification($request, ['boss@example.test'], 2030));
    }

    private function notifier(): AbsenceNotifier
    {
        return static::getContainer()->get(AbsenceNotifier::class);
    }

    private function request(User $user, string $start, ?string $end = null, bool $halfDay = false): AbsenceRequest
    {
        return $this->factory->absenceRequest($user, $this->factory->absenceType(), $start, $end, halfDay: $halfDay);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function trans(string $key, array $parameters): string
    {
        return static::getContainer()->get(TranslatorInterface::class)->trans($key, $parameters);
    }
}
