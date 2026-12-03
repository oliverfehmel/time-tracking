<?php

namespace App\Tests\Controller;

use App\Entity\ResetPasswordRequest;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class ResetPasswordControllerTest extends FunctionalTestCase
{
    private const string NEW_PASSWORD = 'Purple-Elephant-Dances-42!';

    public function testRequestForKnownEmailSendsResetMail(): void
    {
        $user = $this->factory->user(email: 'forgetful@example.test');

        $this->requestReset('forgetful@example.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertQueuedEmailCount(1);
        $email = self::getMailerMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);
        self::assertSame('forgetful@example.test', $email->getTo()[0]->getAddress());
        self::assertSame(static::getContainer()->getParameter('app.mail_from'), $email->getFrom()[0]->getAddress());
        self::assertMatchesRegularExpression('#/reset-password/reset/[A-Za-z0-9]+#', (string) $email->getHtmlBody());
        self::assertCount(1, $this->em->getRepository(ResetPasswordRequest::class)->findBy(['user' => $user]));
    }

    public function testRequestForUnknownEmailLooksTheSame(): void
    {
        $this->requestReset('unknown@example.test');

        self::assertResponseRedirects('/reset-password/check-email');
        self::assertQueuedEmailCount(0);
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
    }

    public function testRequestNeedsAnEmailAddress(): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        $this->client->submit($crawler->filter('form')->form(['reset_password_request_form[email]' => '']));

        self::assertResponseStatusCodeSame(422);
        self::assertQueuedEmailCount(0);
    }

    public function testResetWithValidTokenSetsNewPasswordOnce(): void
    {
        $user  = $this->factory->user(email: 'forgetful@example.test');
        $token = $this->requestTokenFor('forgetful@example.test');

        // The token is moved from the URL into the session
        $this->client->request('GET', '/reset-password/reset/' . $token);
        self::assertResponseRedirects('/reset-password/reset');
        $crawler = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]'  => self::NEW_PASSWORD,
            'change_password_form[plainPassword][second]' => self::NEW_PASSWORD,
        ]));

        self::assertResponseRedirects('/');
        $user = $this->reload($user);
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, self::NEW_PASSWORD));
        self::assertCount(0, $this->em->getRepository(ResetPasswordRequest::class)->findBy(['user' => $user]));

        // The same link cannot be used again
        $this->client->request('GET', '/reset-password/reset/' . $token);
        $this->client->followRedirect();
        self::assertResponseRedirects('/reset-password');
    }

    public function testResetRejectsPasswordOverTheHasherLimit(): void
    {
        $user  = $this->factory->user(email: 'forgetful@example.test');
        $hash  = $user->getPassword();
        $token = $this->requestTokenFor('forgetful@example.test');

        $this->client->request('GET', '/reset-password/reset/' . $token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]'  => str_repeat('€', 2000),
            'change_password_form[plainPassword][second]' => str_repeat('€', 2000),
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testResetRejectsMismatchingPasswords(): void
    {
        $user  = $this->factory->user(email: 'forgetful@example.test');
        $hash  = $user->getPassword();
        $token = $this->requestTokenFor('forgetful@example.test');

        $this->client->request('GET', '/reset-password/reset/' . $token);
        $crawler = $this->client->followRedirect();
        $this->client->submit($crawler->filter('form')->form([
            'change_password_form[plainPassword][first]'  => self::NEW_PASSWORD,
            'change_password_form[plainPassword][second]' => 'something else',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form', 'Die Passwörter stimmen nicht überein');
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testInvalidTokenIsRejected(): void
    {
        $this->client->request('GET', '/reset-password/reset/not-a-valid-token');
        $this->client->followRedirect();

        self::assertResponseRedirects('/reset-password');
        $flashes = $this->client->getRequest()->getSession()->getFlashBag()->peek('reset_password_error');
        self::assertCount(1, $flashes);
    }

    public function testResetPageWithoutTokenIsNotFound(): void
    {
        $this->client->request('GET', '/reset-password/reset');

        self::assertResponseStatusCodeSame(404);
    }

    private function requestReset(string $email): void
    {
        $crawler = $this->client->request('GET', '/reset-password');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form')->form(['reset_password_request_form[email]' => $email]));
    }

    private function requestTokenFor(string $email): string
    {
        $this->requestReset($email);
        self::assertSame(1, preg_match('#/reset-password/reset/([A-Za-z0-9]+)#', (string) self::getMailerMessage()->getHtmlBody(), $match));
        // Start with a fresh browser session, as when the link is opened from the mail
        $this->client->restart();

        return $match[1];
    }
}
