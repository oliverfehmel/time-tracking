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

    public function testAdminListsUsersWithTheirOvertimeBalanceStart(): void
    {
        $employee = $this->factory->user(name: 'Erika Muster');
        $employee->setBalanceStartDate(new \DateTimeImmutable('2026-04-01'));
        $employee->setOpeningBalanceMinutes(-150);
        $this->factory->save($employee);
        $this->actAs($this->factory->admin());

        $users = array_column($this->callTool('admin_list_users')['users'], null, 'name');

        self::assertSame('2026-04-01', $users['Erika Muster']['balanceStartDate']);
        self::assertSame('-2:30', $users['Erika Muster']['openingBalance']);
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

    public function testAbsenceRulesAreReportedAsToolErrors(): void
    {
        $me       = $this->factory->user();
        $this->factory->absenceType('mcp-quota', requiresQuota: true, defaultYearlyQuotaDays: 2.0);
        $rejected = $this->factory->absenceRequest($me, $this->factory->absenceType(), '2026-11-02', status: AbsenceRequest::STATUS_REJECTED);
        $this->actAs($me);

        // Mon 2026-11-09 … Wed 11-11: three workdays, two in the quota
        self::assertStringContainsString('(quota_exceeded)', $this->toolError('request_absence', ['type' => 'mcp-quota', 'startDate' => '2026-11-09', 'endDate' => '2026-11-11']));
        self::assertStringContainsString('(half_days_disabled)', $this->toolError('request_absence', ['type' => 'mcp-quota', 'startDate' => '2026-11-09', 'halfDay' => true]));
        self::assertStringContainsString('(end_before_start)', $this->toolError('request_absence', ['type' => 'mcp-quota', 'startDate' => '2026-11-11', 'endDate' => '2026-11-09']));
        self::assertStringContainsString('Ungültiges Datum', $this->toolError('request_absence', ['type' => 'mcp-quota', 'startDate' => '9.11.2026']));
        self::assertStringContainsString('(cannot_cancel)', $this->toolError('cancel_absence_request', ['id' => $rejected->getId()]));

        self::assertSame(1, $this->em->getRepository(AbsenceRequest::class)->count(['requestedBy' => $me]));
    }

    public function testHalfDayRequestWhenEnabled(): void
    {
        $this->factory->settings(['halfDaysEnabled' => true]);
        $me = $this->factory->user();
        $this->factory->absenceType('mcp-half', requiresApproval: false);
        $this->actAs($me);

        $request = $this->callTool('request_absence', ['type' => 'mcp-half', 'startDate' => '2026-11-09', 'halfDay' => true, 'comment' => '  Arzt  '])['request'];

        self::assertTrue($request['halfDay']);
        self::assertEquals(0.5, $request['days']);
        self::assertSame('Arzt', $request['comment']);
        self::assertSame('2026-11-09', $request['endDate'], 'the end defaults to the start');
        self::assertStringContainsString('(half_day_single_day)', $this->toolError('request_absence', ['type' => 'mcp-half', 'startDate' => '2026-11-16', 'endDate' => '2026-11-17', 'halfDay' => true]));
    }

    public function testListFiltersByYearAndStatus(): void
    {
        $me   = $this->factory->user();
        $type = $this->factory->absenceType();
        $a    = $this->factory->absenceRequest($me, $type, '2026-03-02');
        $b    = $this->factory->absenceRequest($me, $type, '2026-12-30', '2027-01-04', AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($me, $type, '2025-06-02');
        $this->factory->absenceRequest($this->factory->user(), $type, '2026-03-03');
        $this->actAs($me, ApiToken::SCOPE_READ);

        self::assertSame([$b->getId(), $a->getId()], array_column($this->callTool('list_absence_requests')['requests'], 'id'), 'newest first, own only');
        self::assertSame([$b->getId()], array_column($this->callTool('list_absence_requests', ['year' => 2027])['requests'], 'id'), 'a request across the new year counts in both');
        self::assertSame([$a->getId()], array_column($this->callTool('list_absence_requests', ['status' => 'pending'])['requests'], 'id'));

        $response = $this->rpc('tools/call', ['name' => 'list_absence_requests', 'arguments' => ['status' => 'open']]);
        self::assertSame(-32602, $response['error']['code'] ?? null, 'the schema only allows the known statuses');
    }

    public function testHolidaysBetweenTwoDays(): void
    {
        $me = $this->factory->user();
        $this->factory->holiday('2026-01-06', [$me], name: 'Dreikönig');
        $this->factory->holiday('2026-12-24', [$me], name: 'Heiligabend');
        $this->factory->holiday('2027-01-01', [$me], name: 'Neujahr');
        $this->actAs($me, ApiToken::SCOPE_READ);

        self::assertSame(['Dreikönig', 'Heiligabend'], array_column($this->callTool('list_holidays')['holidays'], 'name'), 'defaults to the current year');
        self::assertSame(['Heiligabend'], array_column($this->callTool('list_holidays', ['from' => '2026-12-01'])['holidays'], 'name'), 'to defaults to the end of that year');
        self::assertSame(['Heiligabend', 'Neujahr'], array_column($this->callTool('list_holidays', ['from' => '2026-12-24', 'to' => '2027-01-01'])['holidays'], 'name'));
        self::assertStringContainsString('Ungültiges Datum', $this->toolError('list_holidays', ['from' => '24.12.2026']));
    }

    public function testAdminsRequestListAndCancelForOtherUsers(): void
    {
        $employee = $this->factory->user();
        $this->factory->absenceType('mcp-admin', requiresApproval: false);
        $foreign  = $this->factory->absenceRequest($employee, $this->factory->absenceType(), '2026-11-20');
        $this->actAs($this->factory->admin());

        $created = $this->callTool('request_absence', ['type' => 'mcp-admin', 'startDate' => '2026-11-23', 'userId' => $employee->getId()]);
        self::assertSame($employee->getId(), $created['request']['userId']);
        self::assertSame(AbsenceRequest::STATUS_APPROVED, $created['request']['status']);

        $list = $this->callTool('list_absence_requests', ['userId' => $employee->getId()]);
        self::assertSame($employee->getId(), $list['userId']);
        self::assertEqualsCanonicalizing([$created['request']['id'], $foreign->getId()], array_column($list['requests'], 'id'));

        self::assertSame(AbsenceRequest::STATUS_CANCELLED, $this->callTool('cancel_absence_request', ['id' => $foreign->getId()])['request']['status']);
        self::assertStringContainsString('Nicht gefunden', $this->toolError('cancel_absence_request', ['id' => 999999]));
    }

    public function testAdminDecisionRulesAreToolErrors(): void
    {
        $employee  = $this->factory->user();
        $type      = $this->factory->absenceType();
        $approved  = $this->factory->absenceRequest($employee, $type, '2026-11-16', status: AbsenceRequest::STATUS_APPROVED);
        $cancelled = $this->factory->absenceRequest($employee, $type, '2026-11-17', status: AbsenceRequest::STATUS_CANCELLED);
        $pending   = $this->factory->absenceRequest($employee, $type, '2026-11-18');
        $this->actAs($this->factory->admin());

        self::assertStringContainsString('(not_pending)', $this->toolError('admin_approve_absence_request', ['id' => $approved->getId()]));
        self::assertStringContainsString('(not_pending)', $this->toolError('admin_reject_absence_request', ['id' => $cancelled->getId(), 'reason' => 'zu spät']));
        self::assertStringContainsString('(reason_required)', $this->toolError('admin_reject_absence_request', ['id' => $pending->getId(), 'reason' => '   ']));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('admin_approve_absence_request', ['id' => 999999]));
        self::assertStringContainsString('Nicht gefunden', $this->toolError('admin_reject_absence_request', ['id' => 999999, 'reason' => 'x']));

        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->reload($pending)->getStatus());
        self::assertSame(AbsenceRequest::STATUS_CANCELLED, $this->reload($cancelled)->getStatus());
        self::assertQueuedEmailCount(0);
    }
}
