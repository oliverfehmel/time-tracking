<?php

namespace App\Tests\Controller;

use App\Entity\User;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class SecurityControllerTest extends FunctionalTestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testLoginPageRenders(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('input[name="_username"]');
        self::assertSelectorExists('input[name="_password"]');
        self::assertSelectorExists('input[name="_csrf_token"]');
    }

    public function testLoginWithCorrectPasswordSetsRememberMeCookie(): void
    {
        $user = $this->userWithPassword();

        $this->login((string) $user->getEmail(), self::PASSWORD);

        self::assertResponseRedirects('/');
        self::assertResponseHasCookie('REMEMBERME');
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame($user->getEmail(), $this->loggedInEmail());
    }

    public function testLoginWithWrongPasswordShowsErrorAndKeepsUsername(): void
    {
        $user = $this->userWithPassword();

        $this->login((string) $user->getEmail(), 'wrong password');

        self::assertResponseRedirects('/login');
        $crawler = $this->client->followRedirect();
        self::assertSelectorExists('.alert');
        self::assertSame($user->getEmail(), $crawler->filter('input[name="_username"]')->attr('value'));
        self::assertNull($this->loggedInEmail());
    }

    public function testLoginWithUnknownUserFails(): void
    {
        $this->login('nobody@example.test', self::PASSWORD);

        self::assertResponseRedirects('/login');
        $this->client->followRedirect();
        self::assertSelectorExists('.alert');
    }

    public function testRememberMeCookieLogsInAgain(): void
    {
        $user = $this->userWithPassword();
        $this->login((string) $user->getEmail(), self::PASSWORD);
        $cookie = $this->client->getCookieJar()->get('REMEMBERME');
        self::assertNotNull($cookie);

        // A new browser session that only has the remember-me cookie
        $this->client->getCookieJar()->clear();
        $this->client->getCookieJar()->set($cookie);
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertSame($user->getEmail(), $this->loggedInEmail());
    }

    public function testLogoutEndsTheSessionAndForgetsTheUser(): void
    {
        $user = $this->userWithPassword();
        $this->login((string) $user->getEmail(), self::PASSWORD);
        self::assertNotNull($this->client->getCookieJar()->get('REMEMBERME'));
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();

        $this->client->request('GET', '/logout');

        self::assertResponseRedirects('/');
        self::assertNull($this->client->getCookieJar()->get('REMEMBERME'), 'The remember-me cookie would log the user in again');
        $this->client->followRedirect();
        self::assertResponseRedirects('/login');
    }

    private function userWithPassword(): User
    {
        $user = $this->factory->user();
        $user->setPassword(static::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));

        return $this->factory->save($user);
    }

    private function login(string $email, string $password): void
    {
        $crawler = $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_username'   => $email,
            '_password'   => $password,
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);
    }

    private function loggedInEmail(): ?string
    {
        return static::getContainer()->get('security.token_storage')->getToken()?->getUserIdentifier();
    }
}
