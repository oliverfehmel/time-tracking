<?php

namespace App\Tests\Mcp;

use App\Entity\Holiday;
use App\Tests\Support\McpTestCase;

/**
 * Holiday administration through MCP (admins only). "now" is 2026-11-05.
 */
final class AdminHolidayToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testAdminCreatesListsUpdatesAndDeletesAHoliday(): void
    {
        $anna  = $this->factory->user(name: 'Anna');
        $ben   = $this->factory->user(name: 'Ben');
        $admin = $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_holiday', ['name' => 'Reformationstag', 'date' => '2026-10-31', 'userIds' => [$anna->getId()]])['holiday'];
        self::assertSame('2026-10-31', $created['date']);
        self::assertFalse($created['halfDay']);
        self::assertSame([['id' => $anna->getId(), 'name' => 'Anna']], $created['users']);

        $listed = $this->callTool('admin_list_holidays')['holidays'];
        self::assertContains($created['id'], array_column($listed, 'id'));
        self::assertSame([$created['id']], array_column($this->callTool('admin_list_holidays', ['userId' => $anna->getId()])['holidays'], 'id'));
        self::assertSame([], $this->callTool('admin_list_holidays', ['userId' => $ben->getId()])['holidays']);
        self::assertSame([], $this->callTool('admin_list_holidays', ['from' => '2027-01-01'])['holidays']);

        $updated = $this->callTool('admin_update_holiday', ['id' => $created['id'], 'allUsers' => true, 'date' => '2026-11-01'])['holiday'];
        self::assertSame('2026-11-01', $updated['date']);
        self::assertSame('Reformationstag', $updated['name'], 'unchanged');
        self::assertEqualsCanonicalizing([$anna->getId(), $ben->getId(), $admin->getId()], array_column($updated['users'], 'id'));

        self::assertSame([], $this->callTool('admin_update_holiday', ['id' => $created['id'], 'userIds' => []])['holiday']['users']);

        $this->callTool('admin_delete_holiday', ['id' => $created['id']]);
        $this->em->clear();
        self::assertNull($this->em->find(Holiday::class, $created['id']));
    }

    public function testRulesAreToolErrors(): void
    {
        $existing = $this->factory->holiday('2026-12-24', name: 'Heiligabend');
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('(duplicate)', $this->toolError('admin_create_holiday', ['name' => 'Heiligabend', 'date' => '2026-12-24']));
        self::assertStringContainsString('(half_days_disabled)', $this->toolError('admin_create_holiday', ['name' => 'Silvester', 'date' => '2026-12-31', 'halfDay' => true]));
        self::assertStringContainsString('(unknown_user)', $this->toolError('admin_update_holiday', ['id' => $existing->getId(), 'userIds' => [999999]]));
        self::assertStringContainsString('Ungültiges Datum', $this->toolError('admin_create_holiday', ['name' => 'X', 'date' => '31.12.2026']));
        self::assertStringContainsString('name:', $this->toolError('admin_create_holiday', ['name' => ' ', 'date' => '2026-12-31']));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('admin_delete_holiday', ['id' => 999999]));
        self::assertStringContainsString('nicht beides', $this->toolError('admin_update_holiday', ['id' => $existing->getId(), 'userIds' => [], 'allUsers' => true]));
        // Items that are not ids are refused before the tool runs (intval would have made them user 1)
        foreach ([[true], [['id' => 7]], ['7']] as $userIds) {
            $response = $this->rpc('tools/call', ['name' => 'admin_update_holiday', 'arguments' => ['id' => $existing->getId(), 'userIds' => $userIds]]);
            self::assertArrayHasKey('error', $response, json_encode($userIds));
        }

        self::assertFalse($this->reload($existing)->isHalfDay());
        self::assertCount(1, $this->em->getRepository(Holiday::class)->findAll());
    }

    public function testHalfDayHolidaysWhileEnabled(): void
    {
        $this->factory->settings(['halfDaysEnabled' => true]);
        $this->actAs($this->factory->admin());

        self::assertTrue($this->callTool('admin_create_holiday', ['name' => 'Silvester', 'date' => '2026-12-31', 'halfDay' => true])['holiday']['halfDay']);
    }
}
