<?php

namespace App\Tests\Controller;

use App\Entity\OAuthGrant;
use App\Entity\User;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

final class UserControllerTest extends FunctionalTestCase
{
    public function testIndexListsUsersByName(): void
    {
        $this->factory->user(name: 'Zoe Zimmer');
        $this->factory->user(name: 'Anna Adler');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users');

        self::assertResponseIsSuccessful();
        $rows = $crawler->filter('tbody tr')->each(static fn($tr) => $tr->text());
        $names = array_values(array_filter(
            array_map(static fn(string $row) => str_contains($row, 'Zoe Zimmer') ? 'Zoe Zimmer' : (str_contains($row, 'Anna Adler') ? 'Anna Adler' : null), $rows),
        ));
        self::assertSame(['Anna Adler', 'Zoe Zimmer'], $names);
    }

    public function testCreateUserHashesPasswordAndConvertsHoursToMinutes(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $form    = $crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'            => 'new.colleague@example.test',
            'user_create[name]'             => 'New Colleague',
            'user_create[dailyWorkMinutes]' => '7.5',
            'user_create[plainPassword]'    => 'correct horse battery',
            'user_create[timeZone]'         => 'America/New_York',
        ]);
        $form['user_create[roles]'][1]->tick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('success', 'flash.user_created');
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'new.colleague@example.test']);
        self::assertSame('New Colleague', $user->getName());
        self::assertSame(450, $user->getDailyWorkMinutes());
        self::assertSame('America/New_York', $user->getTimeZone());
        self::assertContains('ROLE_ADMIN', $user->getRoles());
        self::assertNotSame('correct horse battery', $user->getPassword());
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($user, 'correct horse battery'));
    }

    public function testCreateUserValidatesInput(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => 'not-an-email',
            'user_create[name]'          => 'Someone',
            'user_create[plainPassword]' => 'short',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorCount(2, '.invalid-feedback');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'not-an-email']));
    }

    public function testEditWithoutPasswordKeepsThePassword(): void
    {
        $user = $this->factory->user(name: 'Old Name');
        $hash = $user->getPassword();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form([
            'user_edit[name]'             => 'New Name',
            'user_edit[dailyWorkMinutes]' => '6',
        ]));

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('success', 'flash.user_saved');
        $user = $this->reload($user);
        self::assertSame('New Name', $user->getName());
        self::assertSame(360, $user->getDailyWorkMinutes());
        self::assertSame($hash, $user->getPassword());
    }

    public function testEditWithPasswordSetsNewPassword(): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form([
            'user_edit[plainPassword]' => 'a brand new secret',
        ]));

        self::assertResponseRedirects('/admin/users');
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($this->reload($user), 'a brand new secret'));
    }

    public function testEditRejectsTooShortPassword(): void
    {
        $user = $this->factory->user();
        $hash = $user->getPassword();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form([
            'user_edit[plainPassword]' => 'short',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testEditUnknownUserIsNotFound(): void
    {
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/users/999999999/edit');

        self::assertResponseStatusCodeSame(404);
    }

    public function testDeleteUser(): void
    {
        $user   = $this->factory->user();
        $userId = $user->getId();
        $this->loginAs($this->factory->admin());

        $action = "/admin/users/$userId/delete";
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor('/admin/users', $action)]);

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('success', 'flash.user_deleted');
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $userId));
    }

    public function testDeleteWithInvalidCsrfTokenKeepsUser(): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $this->client->request('POST', '/admin/users/' . $user->getId() . '/delete', ['_token' => 'invalid']);

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNotNull($this->reload($user));
    }

    public function testDeleteRequiresPost(): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $this->client->request('GET', '/admin/users/' . $user->getId() . '/delete');

        self::assertResponseStatusCodeSame(405);
    }

    public function testAdminSeesAndRevokesConnectedAppOfUser(): void
    {
        $user    = $this->factory->user();
        $grant   = $this->factory->oauthGrant($user, clientName: 'Claude Desktop');
        $grantId = $grant->getId();
        $this->loginAs($this->factory->admin());

        $page = '/admin/users/' . $user->getId() . '/edit';
        $this->client->request('GET', $page);
        self::assertSelectorTextContains('body', 'Claude Desktop');

        $action = "/admin/users/oauth-grants/$grantId/revoke";
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor($page, $action)]);

        self::assertResponseRedirects($page);
        $this->assertFlash('success', 'oauth.connections.revoked');
        $this->em->clear();
        self::assertNull($this->em->find(OAuthGrant::class, $grantId));
    }

    public function testRevokeConnectedAppWithInvalidCsrfTokenKeepsIt(): void
    {
        $user  = $this->factory->user();
        $grant = $this->factory->oauthGrant($user);
        $this->loginAs($this->factory->admin());

        $this->client->request('POST', '/admin/users/oauth-grants/' . $grant->getId() . '/revoke', ['_token' => 'invalid']);

        self::assertResponseRedirects('/admin/users/' . $user->getId() . '/edit');
        $this->assertFlash('error', 'flash.invalid_csrf');
        self::assertNotNull($this->reload($grant));
    }

    public function testAdminCanImpersonateUserAndSwitchBack(): void
    {
        $admin = $this->factory->admin();
        $user  = $this->factory->user(name: 'Impersonated Person');
        $this->loginAs($admin);

        $this->client->request('GET', '/?_switch_user=' . urlencode((string) $user->getEmail()));
        self::assertResponseRedirects();
        $this->client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSame($user->getEmail(), $this->loggedInEmail());

        // While impersonating, the admin area is closed
        $this->client->request('GET', '/admin/users');
        self::assertResponseStatusCodeSame(403);

        $this->client->request('GET', '/?_switch_user=_exit');
        self::assertResponseRedirects();
        self::assertSame($admin->getEmail(), $this->loggedInEmail());
    }

    public function testRegularUserCannotImpersonate(): void
    {
        $other = $this->factory->user();
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/?_switch_user=' . urlencode((string) $other->getEmail()));

        self::assertResponseStatusCodeSame(403);
    }

    private function loggedInEmail(): ?string
    {
        return static::getContainer()->get('security.token_storage')->getToken()?->getUserIdentifier();
    }
}
