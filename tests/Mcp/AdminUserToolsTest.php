<?php

namespace App\Tests\Mcp;

use App\Entity\User;
use App\Tests\Support\McpTestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * User administration through MCP (admins only).
 */
final class AdminUserToolsTest extends McpTestCase
{
    public function testAdminCreatesUpdatesAndDeletesAUser(): void
    {
        $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_user', [
            'email' => ' anna@example.test ', 'name' => 'Anna Admin', 'password' => 'secret123', 'dailyWorkMinutes' => 420, 'timeZone' => 'America/New_York',
        ])['user'];
        self::assertSame([
            'name' => 'Anna Admin', 'email' => 'anna@example.test', 'admin' => false, 'dailyWorkMinutes' => 420, 'timeZone' => 'America/New_York', 'balanceStartDate' => null, 'openingBalance' => '+0:00',
        ], array_diff_key($created, ['id' => 0]));
        self::assertContains($created['id'], array_column($this->callTool('admin_list_users')['users'], 'id'));

        $stored = $this->em->find(User::class, $created['id']);
        self::assertTrue(static::getContainer()->get(UserPasswordHasherInterface::class)->isPasswordValid($stored, 'secret123'));

        $updated = $this->callTool('admin_update_user', ['userId' => $created['id'], 'admin' => true, 'timeZone' => 'default', 'name' => 'Anna Muster'])['user'];
        self::assertTrue($updated['admin']);
        self::assertSame('Anna Muster', $updated['name']);
        self::assertSame('anna@example.test', $updated['email'], 'unchanged');
        self::assertSame(420, $updated['dailyWorkMinutes'], 'unchanged');
        self::assertSame('UTC', $updated['timeZone'], 'the organisation default of the test suite');
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $created['id'])->getTimeZone());

        self::assertSame($created['id'], $this->callTool('admin_delete_user', ['userId' => $created['id']])['deleted']['id']);
        $this->em->clear();
        self::assertNull($this->em->find(User::class, $created['id']));
    }

    public function testPasswordIsChangedOnlyWhenGiven(): void
    {
        $user = $this->factory->user();
        $this->actAs($this->factory->admin());
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $this->callTool('admin_update_user', ['userId' => $user->getId(), 'password' => 'new-secret-1']);
        $this->em->clear();
        self::assertTrue($hasher->isPasswordValid($this->em->find(User::class, $user->getId()), 'new-secret-1'));

        $this->callTool('admin_update_user', ['userId' => $user->getId(), 'name' => 'Renamed']);
        $this->em->clear();
        self::assertTrue($hasher->isPasswordValid($this->em->find(User::class, $user->getId()), 'new-secret-1'), 'unchanged');
    }

    public function testBalanceStartAndOpeningBalance(): void
    {
        $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_user', [
            'email' => 'new@example.test', 'name' => 'New', 'password' => 'secret123', 'dailyWorkMinutes' => 480, 'balanceStartDate' => '2026-04-01', 'openingBalanceMinutes' => -150,
        ])['user'];
        self::assertSame('2026-04-01', $created['balanceStartDate']);
        self::assertSame('-2:30', $created['openingBalance']);

        $updated = $this->callTool('admin_update_user', ['userId' => $created['id'], 'openingBalanceMinutes' => 90])['user'];
        self::assertSame('2026-04-01', $updated['balanceStartDate'], 'unchanged');
        self::assertSame('+1:30', $updated['openingBalance']);

        $cleared = $this->callTool('admin_update_user', ['userId' => $created['id'], 'balanceStartDate' => 'none'])['user'];
        self::assertNull($cleared['balanceStartDate']);
        $this->em->clear();
        $stored = $this->em->find(User::class, $created['id']);
        self::assertNull($stored->getBalanceStartDate());
        self::assertSame(90, $stored->getOpeningBalanceMinutes());

        self::assertStringContainsString('balanceStartDate:', $this->toolError('admin_update_user', ['userId' => $created['id'], 'balanceStartDate' => '1969-12-31']));
        self::assertStringContainsString('2026-02-30', $this->toolError('admin_update_user', ['userId' => $created['id'], 'balanceStartDate' => '2026-02-30']));
    }

    public function testRulesAreToolErrors(): void
    {
        $admin    = $this->factory->admin();
        $taken    = $this->factory->user('taken@example.test');
        $withData = $this->factory->user();
        $this->factory->timeEntry($withData, '2026-11-04 08:00', '2026-11-04 12:00');
        $this->actAs($admin);

        self::assertStringContainsString('(duplicate)', $this->toolError('admin_create_user', ['email' => 'taken@example.test', 'name' => 'X', 'password' => 'secret123', 'dailyWorkMinutes' => 480]));
        self::assertStringContainsString('bereits verwendet', $this->toolError('admin_update_user', ['userId' => $withData->getId(), 'email' => 'taken@example.test']));
        self::assertStringContainsString('(cannot_demote_self)', $this->toolError('admin_update_user', ['userId' => $admin->getId(), 'admin' => false]));
        self::assertStringContainsString('(cannot_delete_self)', $this->toolError('admin_delete_user', ['userId' => $admin->getId()]));
        self::assertStringContainsString('(still_referenced)', $this->toolError('admin_delete_user', ['userId' => $withData->getId()]));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('admin_update_user', ['userId' => 999999, 'name' => 'X']));

        $this->em->clear();
        self::assertNotNull($this->em->find(User::class, $withData->getId()));
        self::assertSame($withData->getEmail(), $this->em->find(User::class, $withData->getId())->getEmail());
        self::assertContains('ROLE_ADMIN', $this->em->find(User::class, $admin->getId())->getRoles());
        self::assertSame('taken@example.test', $this->em->find(User::class, $taken->getId())->getEmail());
    }

    public function testInvalidInputNamesTheFields(): void
    {
        $user = $this->factory->user();
        $this->actAs($this->factory->admin());

        $error = $this->toolError('admin_create_user', ['email' => 'no-mail', 'name' => ' ', 'password' => 'secret123', 'dailyWorkMinutes' => 480, 'timeZone' => 'Mars/Olympus']);
        self::assertStringContainsString('Ungültige Eingabe', $error);
        foreach (['email:', 'name:', 'timeZone:'] as $field) {
            self::assertStringContainsString($field, $error);
        }

        self::assertStringContainsString('timeZone:', $this->toolError('admin_update_user', ['userId' => $user->getId(), 'timeZone' => 'Mars/Olympus']));
        self::assertNull($this->reload($user)->getTimeZone());
    }

    public function testLegacyValuesDoNotBlockChangesOfOtherFields(): void
    {
        $user = $this->factory->user('legacy-without-at');
        $this->actAs($this->factory->admin());

        self::assertSame(300, $this->callTool('admin_update_user', ['userId' => $user->getId(), 'dailyWorkMinutes' => 300])['user']['dailyWorkMinutes']);
    }
}
