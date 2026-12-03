<?php

namespace App\Tests\Controller;

use App\Entity\OAuthGrant;
use App\Entity\ResetPasswordRequest;
use App\Entity\User;
use App\Tests\Support\FunctionalTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

final class UserControllerTest extends FunctionalTestCase
{
    public function testIndexListsUsersByName(): void
    {
        $this->factory->user(name: 'Zoe Zimmer');
        $this->factory->user(name: 'Anna Adler');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users');

        self::assertResponseIsSuccessful();
        $names = $crawler->filter('tbody tr td:first-child')->each(static fn($td) => trim($td->text()));
        self::assertSame(['Anna Adler', 'Zoe Zimmer'], array_values(array_intersect($names, ['Anna Adler', 'Zoe Zimmer'])));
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

    public function testCreateUserWithBalanceStartAndOpeningBalanceInHours(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'                            => 'balance.colleague@example.test',
            'user_create[name]'                             => 'Balance Colleague',
            'user_create[dailyWorkMinutes]'                 => '8',
            'user_create[plainPassword]'                    => 'correct horse battery',
            'user_create[balance][balanceStartDate]'        => '2030-04-01',
            'user_create[balance][openingBalanceMinutes]'   => '-12.5',
        ]));

        self::assertResponseRedirects('/admin/users');
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => 'balance.colleague@example.test']);
        self::assertSame('2030-04-01', $user->getBalanceStartDate()?->format('Y-m-d'));
        self::assertSame(-750, $user->getOpeningBalanceMinutes());
    }

    public function testEditUserClearsBalanceStartAndOpeningBalance(): void
    {
        $user = $this->factory->user();
        $user->setBalanceStartDate(new \DateTimeImmutable('2030-04-01'));
        $user->setOpeningBalanceMinutes(90);
        $this->factory->save($user);
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        self::assertSame('2030-04-01', $crawler->filter('#user_edit_balance_balanceStartDate')->attr('value'));
        self::assertSame('1.50', $crawler->filter('#user_edit_balance_openingBalanceMinutes')->attr('value'));
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form([
            'user_edit[balance][balanceStartDate]'      => '',
            'user_edit[balance][openingBalanceMinutes]' => '',
        ]));

        self::assertResponseRedirects();
        $user = $this->reload($user);
        self::assertNull($user->getBalanceStartDate());
        self::assertSame(0, $user->getOpeningBalanceMinutes());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function openingBalanceOutOfRange(): iterable
    {
        yield 'just above 10,000 hours' => ['10000.25'];
        yield 'far below'               => ['-99999999999999'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('openingBalanceOutOfRange')]
    public function testOpeningBalanceOutOfRangeIsAFieldError(string $hours): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[balance][openingBalanceMinutes]' => $hours]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_edit_balance_openingBalanceMinutes.is-invalid');
        self::assertSelectorTextContains('.invalid-feedback', '10.000');
        self::assertSame(0, $this->reload($user)->getOpeningBalanceMinutes());
    }

    public function testImplausibleBalanceStartIsAFieldError(): void
    {
        $user = $this->factory->user();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[balance][balanceStartDate]' => '0202-04-01']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_edit_balance_balanceStartDate.is-invalid');
        self::assertSelectorTextContains('.invalid-feedback', '31.12.2999');
        self::assertNull($this->reload($user)->getBalanceStartDate());
    }

    public function testOpeningBalanceAcceptsAnyMinute(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');

        self::assertSame('any', $crawler->filter('#user_create_balance_openingBalanceMinutes')->attr('step'));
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

    public function testCreateUserRequiresName(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => 'nameless@example.test',
            'user_create[name]'          => '',
            'user_create[plainPassword]' => 'long enough password',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_create_name.is-invalid');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'nameless@example.test']));
    }

    public function testTooLongEmailIsAFieldError(): void
    {
        $email = str_repeat('a', 170) . '@example.test';
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => $email,
            'user_create[name]'          => 'Long Mail',
            'user_create[plainPassword]' => 'long enough password',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_create_email.is-invalid');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => $email]));
    }

    public function testPasswordOverTheHasherLimitIsAFieldError(): void
    {
        $user = $this->factory->user();
        $hash = $user->getPassword();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => 'mb.create@example.test',
            'user_create[name]'          => 'Multi Byte',
            'user_create[plainPassword]' => str_repeat('€', 2000),
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_create_plainPassword.is-invalid');
        self::assertNull($this->em->getRepository(User::class)->findOneBy(['email' => 'mb.create@example.test']));

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[plainPassword]' => str_repeat('€', 2000)]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_edit_plainPassword.is-invalid');
        self::assertSame($hash, $this->reload($user)->getPassword());
    }

    public function testInvalidUtf8PasswordIsReportedOnce(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => 'latin1@example.test',
            'user_create[name]'          => 'Latin One',
            'user_create[plainPassword]' => "pass\xE9word-1234",
        ]));

        self::assertResponseStatusCodeSame(422);
        // Length(min) and HashablePassword run in sequence, so the charset error appears only once
        self::assertSelectorTextContains('#user_create_plainPassword_error1', 'UTF-8');
        self::assertSelectorNotExists('#user_create_plainPassword_error2');

        // Same on the edit form
        $user    = $this->factory->user();
        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[plainPassword]' => "pass\xE9word-1234"]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('#user_edit_plainPassword_error1', 'UTF-8');
        self::assertSelectorNotExists('#user_edit_plainPassword_error2');
    }

    public function testEmailIsRequired(): void
    {
        $user = $this->factory->user(email: 'kept@example.test');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => '',
            'user_create[name]'          => 'No Mail',
            'user_create[plainPassword]' => 'long enough password',
        ]));
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_create_email.is-invalid');

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[email]' => '']));
        self::assertResponseStatusCodeSame(422);
        self::assertSame('kept@example.test', $this->reload($user)->getEmail());
    }

    public function testCreateUserRejectsEmailInUse(): void
    {
        $this->factory->user(email: 'taken@example.test');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/new');
        $this->client->submit($crawler->filter('form[name="user_create"]')->form([
            'user_create[email]'         => 'taken@example.test',
            'user_create[name]'          => 'Second Account',
            'user_create[plainPassword]' => 'long enough password',
        ]));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_create_email.is-invalid');
        self::assertCount(1, $this->em->getRepository(User::class)->findBy(['email' => 'taken@example.test']));
    }

    public function testEditUserRejectsEmailInUse(): void
    {
        $this->factory->user(email: 'taken@example.test');
        $user = $this->factory->user(email: 'mine@example.test');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[email]' => 'taken@example.test']));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorExists('#user_edit_email.is-invalid');
        self::assertSame('mine@example.test', $this->reload($user)->getEmail());
    }

    public function testEditUserRequiresName(): void
    {
        $user = $this->factory->user(name: 'Has A Name');
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $user->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[name]' => '']));

        self::assertResponseStatusCodeSame(422);
        self::assertSame('Has A Name', $this->reload($user)->getName());
    }

    public function testAdminCannotRemoveOwnAdminRole(): void
    {
        $admin = $this->factory->admin();
        $this->loginAs($admin);

        $crawler = $this->client->request('GET', '/admin/users/' . $admin->getId() . '/edit');
        $form    = $crawler->filter('form[name="user_edit"]')->form();
        $form['user_edit[roles]'][1]->untick();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        $message = static::getContainer()->get(TranslatorInterface::class)->trans('user.cannot_demote_self', [], 'validators');
        self::assertSelectorTextContains('.invalid-feedback', $message);
        self::assertContains('ROLE_ADMIN', $this->reload($admin)->getRoles());

        // The rejected change must not end up in the session either: the admin stays logged in as admin
        $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
    }

    public function testInvalidEditOfOwnAccountKeepsTheSession(): void
    {
        $this->factory->user(email: 'taken@example.test');
        $admin = $this->factory->admin();
        $this->loginAs($admin);

        $crawler = $this->client->request('GET', '/admin/users/' . $admin->getId() . '/edit');
        $this->client->submit($crawler->filter('form[name="user_edit"]')->form(['user_edit[email]' => 'taken@example.test']));
        self::assertResponseStatusCodeSame(422);

        $this->client->request('GET', '/admin/users');
        self::assertResponseIsSuccessful();
    }

    public function testAdminCanRemoveAdminRoleOfOthers(): void
    {
        $other = $this->factory->admin();
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/admin/users/' . $other->getId() . '/edit');
        $form    = $crawler->filter('form[name="user_edit"]')->form();
        $form['user_edit[roles]'][1]->untick();
        $this->client->submit($form);

        self::assertResponseRedirects('/admin/users');
        self::assertNotContains('ROLE_ADMIN', $this->reload($other)->getRoles());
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

    public function testAdminCannotDeleteOwnAccount(): void
    {
        $admin = $this->factory->admin();
        $this->factory->user();
        $this->loginAs($admin);

        $crawler = $this->client->request('GET', '/admin/users');
        self::assertCount(0, $crawler->filter(sprintf('form[action="/admin/users/%d/delete"]', $admin->getId())));
        self::assertGreaterThan(0, $crawler->filter('form[action$="/delete"]')->count());

        $this->client->request('POST', '/admin/users/' . $admin->getId() . '/delete', ['_token' => 'x']);

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('error', 'user.cannot_delete_self');
        self::assertNotNull($this->reload($admin));
    }

    public function testUserWithRecordedDataIsNotDeleted(): void
    {
        $user = $this->factory->user();
        $this->factory->timeEntry($user, '2030-03-04 08:00:00', '2030-03-04 16:00:00');
        $this->loginAs($this->factory->admin());

        $action = '/admin/users/' . $user->getId() . '/delete';
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor('/admin/users', $action)]);

        self::assertResponseRedirects('/admin/users');
        $this->assertFlash('error', 'user.delete_has_data');
        self::assertNotNull($this->reload($user));
    }

    public function testUserWithPendingPasswordResetCanBeDeleted(): void
    {
        $user   = $this->factory->user();
        $userId = $user->getId();
        $this->factory->save(new ResetPasswordRequest($user, new \DateTimeImmutable('+1 hour'), 'selector1234567890ab', 'hashed-token'));
        $this->loginAs($this->factory->admin());

        $action = "/admin/users/$userId/delete";
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor('/admin/users', $action)]);

        $this->assertFlash('success', 'flash.user_deleted');
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $userId));
    }

    public function testAdminWhoDecidedRequestsOfOthersIsNotDeleted(): void
    {
        $formerAdmin = $this->factory->admin();
        $request     = $this->factory->absenceRequest($this->factory->user(), $this->factory->absenceType(), '2030-03-04');
        $request->approve($formerAdmin);
        $this->factory->save($request);
        $this->loginAs($this->factory->admin());

        $action = '/admin/users/' . $formerAdmin->getId() . '/delete';
        $this->client->request('POST', $action, ['_token' => $this->csrfTokenFor('/admin/users', $action)]);

        $this->assertFlash('error', 'user.delete_has_data');
        self::assertNotNull($this->reload($formerAdmin));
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
