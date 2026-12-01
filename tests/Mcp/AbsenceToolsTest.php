<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceRequest;
use App\Entity\ApiToken;
use App\Security\ApiTokenManager;
use App\Tests\Support\McpTestCase;

/**
 * Absences, quotas, holidays and the admin decisions through MCP. "now" is 2026-11-05.
 */
final class AbsenceToolsTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testRequestListAndCancelAnAbsence(): void
    {
        $me       = $this->factory->user();
        $vacation = $this->factory->absenceType(requiresApproval: false, requiresQuota: true, defaultYearlyQuotaDays: 30.0, name: 'MCP Urlaub');
        $this->actAs($me);

        self::assertContains('MCP Urlaub', array_column($this->callTool('list_absence_types')['types'], 'name'));

        // Mon 2026-11-09 … Fri 2026-11-13: five workdays
        $created = $this->callTool('request_absence', ['type' => 'mcp urlaub', 'startDate' => '2026-11-09', 'endDate' => '2026-11-13']);
        self::assertSame(AbsenceRequest::STATUS_APPROVED, $created['request']['status']);
        self::assertEquals(5, $created['request']['days']);

        $quota = array_values(array_filter($this->callTool('get_absence_quotas')['types'], static fn(array $t) => $t['type'] === 'MCP Urlaub'))[0];
        self::assertEquals(30, $quota['quotaDays']);
        self::assertEquals(5, $quota['approvedDays']);
        self::assertEquals(25, $quota['remainingDays']);

        self::assertCount(1, $this->callTool('list_absence_requests', ['status' => 'approved'])['requests']);
        self::assertStringContainsString('(overlaps_existing)', $this->toolError('request_absence', ['type' => $vacation->getKeyName(), 'startDate' => '2026-11-10']));

        $cancelled = $this->callTool('cancel_absence_request', ['id' => $created['request']['id']]);
        self::assertSame(AbsenceRequest::STATUS_CANCELLED, $cancelled['request']['status']);
    }

    public function testUnknownTypeAndForeignRequests(): void
    {
        $me      = $this->factory->user();
        $other   = $this->factory->user();
        $type    = $this->factory->absenceType(name: 'MCP Sonderurlaub');
        $foreign = $this->factory->absenceRequest($other, $type, '2026-11-20');
        $this->actAs($me);

        self::assertStringContainsString('MCP Sonderurlaub', $this->toolError('request_absence', ['type' => 'Weltreise', 'startDate' => '2026-11-20']));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('cancel_absence_request', ['id' => $foreign->getId()]));
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->reload($foreign)->getStatus());
    }

    public function testHolidaysOfTheUser(): void
    {
        $me = $this->factory->user();
        $this->factory->holiday('2026-12-24', [$me], halfDay: true, name: 'Heiligabend');
        $this->factory->holiday('2026-12-25', [$this->factory->user()], name: 'Nicht meiner');
        $this->actAs($me);

        $holidays = $this->callTool('list_holidays')['holidays'];

        self::assertSame([['date' => '2026-12-24', 'name' => 'Heiligabend', 'halfDay' => true]], $holidays);
    }

    public function testAdminDecidesPendingRequests(): void
    {
        $employee = $this->factory->user(name: 'Erika Muster');
        $admin    = $this->factory->admin();
        $type     = $this->factory->absenceType();
        $first    = $this->factory->absenceRequest($employee, $type, '2026-11-16');
        $second   = $this->factory->absenceRequest($employee, $type, '2026-11-17');
        $own      = $this->factory->absenceRequest($admin, $type, '2026-11-18');
        $this->actAs($admin);

        self::assertContains('Erika Muster', array_column($this->callTool('admin_list_users')['users'], 'name'));
        self::assertEqualsCanonicalizing(
            [$first->getId(), $second->getId(), $own->getId()],
            array_column($this->callTool('admin_list_pending_absence_requests')['requests'], 'id'),
        );

        self::assertSame(AbsenceRequest::STATUS_APPROVED, $this->callTool('admin_approve_absence_request', ['id' => $first->getId()])['request']['status']);
        $rejected = $this->callTool('admin_reject_absence_request', ['id' => $second->getId(), 'reason' => 'Projektabgabe']);
        self::assertSame(AbsenceRequest::STATUS_REJECTED, $rejected['request']['status']);
        self::assertSame('Projektabgabe', $rejected['request']['rejectReason']);

        $this->toolError('admin_approve_absence_request', ['id' => $own->getId()]);
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->reload($own)->getStatus());
    }

    public function testAdminToolsNeedAWriteScopeForDecisions(): void
    {
        $admin   = $this->factory->admin();
        $pending = $this->factory->absenceRequest($this->factory->user(), $this->factory->absenceType(), '2026-11-16');
        $this->actAs($admin, ApiToken::SCOPE_READ);

        self::assertCount(1, $this->callTool('admin_list_pending_absence_requests')['requests']);
        self::assertStringContainsString('nur lesen', $this->toolError('admin_approve_absence_request', ['id' => $pending->getId()]));
    }

    public function testRegularUsersCannotCallAdminToolsEvenByName(): void
    {
        $me = $this->factory->user();
        [, $token] = static::getContainer()->get(ApiTokenManager::class)->create($me, 'x', ApiToken::SCOPE_READ_WRITE, null);
        $this->withBearer($token);
        $this->initialize();

        $response = $this->rpc('tools/call', ['name' => 'admin_list_users', 'arguments' => new \stdClass()]);

        self::assertArrayHasKey('error', $response);
        self::assertStringContainsString('admin_list_users', $response['error']['message']);
    }
}
