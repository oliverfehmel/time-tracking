<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Tests\Support\McpTestCase;

/**
 * Absence types and individual quotas through MCP (admins only). "now" is 2026-11-05.
 */
final class AdminAbsenceTypeToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testAdminCreatesUpdatesAndDeactivatesATypeWithAllSettings(): void
    {
        $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_absence_type', ['name' => 'Fortbildung', 'key' => 'education', 'requiresApproval' => false, 'defaultYearlyQuotaDays' => 5])['type'];
        self::assertSame(
            ['key' => 'education', 'name' => 'Fortbildung', 'active' => true, 'requiresApproval' => false, 'requiresQuota' => true, 'defaultYearlyQuotaDays' => 5, 'allowOverLimit' => false],
            array_diff_key($created, ['id' => 0]),
        );

        $updated = $this->callTool('admin_update_absence_type', ['type' => 'fortbildung', 'defaultYearlyQuotaDays' => 'unlimited', 'allowOverLimit' => true, 'active' => false])['type'];
        self::assertNull($updated['defaultYearlyQuotaDays']);
        self::assertTrue($updated['allowOverLimit']);
        self::assertFalse($updated['active']);
        self::assertFalse($updated['requiresApproval'], 'unchanged');

        // Inactive types are listed for admins and can still be changed, also by id
        self::assertContains('education', array_column($this->callTool('admin_list_absence_types')['types'], 'key'));
        self::assertNotContains('education', array_column($this->callTool('list_absence_types')['types'], 'key'));
        self::assertSame(12.0, (float) $this->callTool('admin_update_absence_type', ['type' => (string) $created['id'], 'defaultYearlyQuotaDays' => '12'])['type']['defaultYearlyQuotaDays']);
    }

    public function testTypeRulesAreToolErrors(): void
    {
        $vacation = $this->factory->absenceType('vacation_mcp', name: 'Urlaub MCP');
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('(duplicate)', $this->toolError('admin_create_absence_type', ['name' => 'Urlaub MCP', 'key' => 'other_key']));
        self::assertStringContainsString('key:', $this->toolError('admin_create_absence_type', ['name' => 'Neu', 'key' => 'Mit Leerzeichen']));
        self::assertStringContainsString('defaultYearlyQuotaDays:', $this->toolError('admin_update_absence_type', ['type' => 'vacation_mcp', 'defaultYearlyQuotaDays' => 2.5]));
        self::assertStringContainsString('defaultYearlyQuotaDays:', $this->toolError('admin_update_absence_type', ['type' => 'vacation_mcp', 'defaultYearlyQuotaDays' => 400]));
        self::assertStringContainsString('„viele“', $this->toolError('admin_update_absence_type', ['type' => 'vacation_mcp', 'defaultYearlyQuotaDays' => 'viele']));
        self::assertStringContainsString('Urlaub MCP', $this->toolError('admin_update_absence_type', ['type' => 'Weltreise', 'name' => 'X']));

        self::assertNull($this->reload($vacation)->getDefaultYearlyQuotaDays());
    }

    public function testAdminSetsListsAndRemovesIndividualQuotas(): void
    {
        $anna     = $this->factory->user(name: 'Anna');
        $vacation = $this->factory->absenceType('vacation_q', requiresQuota: true, defaultYearlyQuotaDays: 30.0, name: 'Urlaub Q');
        $this->factory->quota($this->factory->user(), $vacation, 2025, 20.0);
        $this->actAs($this->factory->admin());

        $quota = $this->callTool('admin_set_absence_quota', ['userId' => $anna->getId(), 'type' => 'vacation_q', 'quotaDays' => 28])['quota'];
        self::assertSame(['userId' => $anna->getId(), 'userName' => 'Anna', 'type' => 'Urlaub Q', 'year' => 2026, 'quotaDays' => 28, 'allowOverLimit' => null], $quota);

        // Setting again changes the same record
        self::assertTrue($this->callTool('admin_set_absence_quota', ['userId' => $anna->getId(), 'type' => 'Urlaub Q', 'quotaDays' => 29, 'allowOverLimit' => true])['quota']['allowOverLimit']);
        self::assertCount(1, $this->em->getRepository(AbsenceQuota::class)->findBy(['user' => $anna, 'year' => 2026]));
        // Omitted, the stored override stays
        self::assertTrue($this->callTool('admin_set_absence_quota', ['userId' => $anna->getId(), 'type' => 'Urlaub Q', 'quotaDays' => 29])['quota']['allowOverLimit']);

        self::assertSame([$anna->getId()], array_column($this->callTool('admin_list_absence_quotas')['quotas'], 'userId'));
        self::assertCount(1, $this->callTool('admin_list_absence_quotas', ['year' => 2025])['quotas']);
        self::assertSame([], $this->callTool('admin_list_absence_quotas', ['year' => 2025, 'userId' => $anna->getId()])['quotas']);

        $effective = array_values(array_filter($this->callTool('get_absence_quotas', ['userId' => $anna->getId()])['types'], static fn(array $t) => $t['type'] === 'Urlaub Q'))[0];
        self::assertEquals(29, $effective['quotaDays']);

        $removed = $this->callTool('admin_remove_absence_quota', ['userId' => $anna->getId(), 'type' => 'vacation_q']);
        self::assertTrue($removed['removed']);
        self::assertEquals(30, $removed['default']);
        self::assertFalse($this->callTool('admin_remove_absence_quota', ['userId' => $anna->getId(), 'type' => 'vacation_q'])['removed']);
    }

    public function testQuotaRulesAreToolErrors(): void
    {
        $anna = $this->factory->user();
        $this->factory->absenceType('vacation_r', requiresQuota: true, defaultYearlyQuotaDays: 30.0);
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('quotaDays:', $this->toolError('admin_set_absence_quota', ['userId' => $anna->getId(), 'type' => 'vacation_r', 'quotaDays' => 27.5]));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('admin_set_absence_quota', ['userId' => 999999, 'type' => 'vacation_r', 'quotaDays' => 5]));
        self::assertSame([], $this->em->getRepository(AbsenceQuota::class)->findBy(['user' => $anna]));

        $this->factory->settings(['halfDaysEnabled' => true]);
        self::assertSame(27.5, (float) $this->callTool('admin_set_absence_quota', ['userId' => $anna->getId(), 'type' => 'vacation_r', 'quotaDays' => 27.5])['quota']['quotaDays']);
    }

    public function testTypeDefaultsWhenCreating(): void
    {
        $this->actAs($this->factory->admin());

        $created = $this->callTool('admin_create_absence_type', ['name' => 'Krank MCP', 'key' => 'sick_mcp', 'requiresQuota' => false])['type'];

        self::assertNull($created['defaultYearlyQuotaDays']);
        self::assertTrue($created['requiresApproval']);
        self::assertNotNull($this->em->find(AbsenceType::class, $created['id']));
    }
}
