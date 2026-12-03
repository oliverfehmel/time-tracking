<?php

namespace App\Tests\Mcp;

use App\Entity\WorkLocationType;
use App\Tests\Support\McpTestCase;

/**
 * Work location types through MCP (admins only).
 */
final class AdminWorkLocationTypeToolsTest extends McpTestCase
{
    public function testAdminCreatesAndUpdatesATypeAndMovesTheDefault(): void
    {
        $previous = $this->factory->workLocationType(default: true);
        $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_work_location_type', ['name' => 'Kunde', 'key' => 'customer', 'icon' => 'fa-solid fa-building', 'default' => true])['type'];
        self::assertSame(['key' => 'customer', 'name' => 'Kunde', 'icon' => 'fa-solid fa-building', 'active' => true, 'default' => true], array_diff_key($created, ['id' => 0]));
        self::assertFalse($this->reload($previous)->isDefault());

        $updated = $this->callTool('admin_update_work_location_type', ['type' => 'kunde', 'icon' => '', 'active' => false])['type'];
        self::assertNull($updated['icon']);
        self::assertFalse($updated['active']);
        self::assertTrue($updated['default'], 'unchanged');

        // Inactive types are listed for admins and can still be changed
        self::assertContains('customer', array_column($this->callTool('admin_list_work_location_types')['types'], 'key'));
        self::assertNotContains('customer', array_column($this->callTool('list_work_location_types')['types'], 'key'));
        self::assertTrue($this->callTool('admin_update_work_location_type', ['type' => (string) $created['id'], 'active' => true])['type']['active']);
    }

    public function testRulesAreToolErrors(): void
    {
        $office = $this->factory->workLocationType('office_mcp');
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('(duplicate)', $this->toolError('admin_create_work_location_type', ['name' => 'Neu', 'key' => 'office_mcp']));
        self::assertStringContainsString('icon:', $this->toolError('admin_update_work_location_type', ['type' => 'office_mcp', 'icon' => '"><script>']));
        self::assertStringContainsString('key:', $this->toolError('admin_create_work_location_type', ['name' => 'Neu', 'key' => 'Mit Leerzeichen']));
        self::assertStringContainsString($office->getName(), $this->toolError('admin_update_work_location_type', ['type' => 'Mond', 'name' => 'X']));

        self::assertNull($this->reload($office)->getIcon());
        self::assertCount(1, $this->em->getRepository(WorkLocationType::class)->findBy(['keyName' => 'office_mcp']));
    }
}
