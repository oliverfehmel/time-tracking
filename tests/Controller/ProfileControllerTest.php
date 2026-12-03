<?php

namespace App\Tests\Controller;

use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class ProfileControllerTest extends FunctionalTestCase
{
    public function testEditOwnProfile(): void
    {
        $user = $this->factory->user(name: 'Old Name');
        $hash = $user->getPassword();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[name]'             => 'New Name',
            'profile[dailyWorkMinutes]' => '7.5',
            'profile[timeZone]'         => 'Europe/Vienna',
        ]));

        self::assertResponseRedirects('/profile');
        $this->assertFlash('success', 'flash.profile_saved');
        $user = $this->reload($user);
        self::assertSame('New Name', $user->getName());
        self::assertSame(450, $user->getDailyWorkMinutes());
        self::assertSame('Europe/Vienna', $user->getTimeZone());
        self::assertSame($hash, $user->getPassword(), 'An empty password field keeps the password');
    }

    public function testProfileWithHalfHourDailyTimeCanBeSavedUnchanged(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 450);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        self::assertSame('7.50', $crawler->filter('#profile_dailyWorkMinutes')->attr('value'));
        $this->client->submit($crawler->filter('form[name="profile"]')->form());

        self::assertResponseRedirects('/profile');
        self::assertSame(450, $this->reload($user)->getDailyWorkMinutes());
    }

    public function testNameAndEmailAreRequired(): void
    {
        $user = $this->factory->user(name: 'Has A Name');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[name]'  => '',
            'profile[email]' => '',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#profile_name.is-invalid');
        self::assertSelectorExists('#profile_email.is-invalid');
        self::assertSame('Has A Name', $this->reload($user)->getName());
    }

    public function testEmailOfAnotherUserIsRejected(): void
    {
        $this->factory->user(email: 'taken@example.test');
        $user = $this->factory->user(email: 'mine@example.test');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form(['profile[email]' => 'taken@example.test']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#profile_email.is-invalid');
        self::assertSame('mine@example.test', $this->reload($user)->getEmail());

        // The rejected address must not end the session
        $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
    }

    public function testInvalidUtf8PasswordIsReportedOnce(): void
    {
        $this->loginAs($this->factory->user());

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[plainPassword][first]'  => "pass\xE9word-1234",
            'profile[plainPassword][second]' => "pass\xE9word-1234",
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#profile_plainPassword_first_error1', 'UTF-8');
        self::assertSelectorNotExists('#profile_plainPassword_first_error2');
    }

    public function testTooLongEmailAndPasswordAreFieldErrors(): void
    {
        $user = $this->factory->user(email: 'mine@example.test');
        $hash = $user->getPassword();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[email]'                 => str_repeat('a', 170) . '@example.test',
            'profile[plainPassword][first]'  => str_repeat('€', 2000),
            'profile[plainPassword][second]' => str_repeat('€', 2000),
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#profile_email.is-invalid');
        self::assertSelectorExists('#profile_plainPassword_first.is-invalid');
        $user = $this->reload($user);
        self::assertSame('mine@example.test', $user->getEmail());
        self::assertSame($hash, $user->getPassword());
    }

    public function testInvalidEmailIsRejected(): void
    {
        $user = $this->factory->user(email: 'valid@example.test');
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form(['profile[email]' => 'not-an-email']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('valid@example.test', $this->reload($user)->getEmail());
    }

    public function testInvalidChangeDoesNotEndTheSession(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[email]'            => 'changed@example.test',
            'profile[dailyWorkMinutes]' => '25',
        ]));
        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/profile');
        self::assertResponseIsSuccessful();
    }

    public function testChangePassword(): void
    {
        $user = $this->factory->user();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[plainPassword][first]'  => 'my new password',
            'profile[plainPassword][second]' => 'my new password',
        ]));

        self::assertResponseRedirects('/profile');
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->reload($user), 'my new password'));
    }

    public function testPasswordsMustMatch(): void
    {
        $user = $this->factory->user();
        $hash = $user->getPassword();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[plainPassword][first]'  => 'my new password',
            'profile[plainPassword][second]' => 'another password',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('form[name="profile"]', 'Die Passwörter stimmen nicht überein');
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testPasswordMustBeLongEnough(): void
    {
        $user = $this->factory->user();
        $hash = $user->getPassword();
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form([
            'profile[plainPassword][first]'  => 'short',
            'profile[plainPassword][second]' => 'short',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testDailyWorkTimeMustFitIntoADay(): void
    {
        $user = $this->factory->user(dailyWorkMinutes: 480);
        $this->loginAs($user);

        $crawler = $this->client->request('GET', '/profile');
        $this->client->submit($crawler->filter('form[name="profile"]')->form(['profile[dailyWorkMinutes]' => '25']));

        self::assertResponseStatusCodeSame(422);
        // One message, in hours (the value is stored in minutes)
        $message = static::getContainer()->get(TranslatorInterface::class)->trans('user.daily_work_minutes.range', [], 'validators');
        self::assertSelectorCount(1, '#profile_dailyWorkMinutes_error1');
        self::assertSelectorNotExists('#profile_dailyWorkMinutes_error2');
        self::assertSelectorTextContains('#profile_dailyWorkMinutes_error1', $message);
        self::assertSame(480, $this->reload($user)->getDailyWorkMinutes());
    }

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/profile');

        self::assertResponseRedirects('/login');
    }
}
