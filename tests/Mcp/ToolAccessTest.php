<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceRequest;
use App\Entity\ApiToken;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Security\ApiTokenManager;
use App\Tests\Support\McpTestCase;

/**
 * Every writing tool refuses a read-only credential, and every tool that takes a userId or an id refuses foreign
 * data for regular users — so dropping one assertCanWrite()/targetUser()/ensureAccess() call fails a test.
 */
final class ToolAccessTest extends McpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::mockTime('2026-11-05 10:00:00');
    }

    public function testEveryWritingToolRefusesAReadOnlyCredential(): void
    {
        $me = $this->factory->admin();
        ['calls' => $calls, 'entry' => $entry, 'absence' => $absence, 'foreign' => $foreign] = $this->writingCalls($me);
        $this->actAs($me, ApiToken::SCOPE_READ);

        foreach ($calls as $tool => $arguments) {
            self::assertStringContainsString('nur lesen', $this->toolError($tool, $arguments), $tool);
        }

        $this->em->clear();
        self::assertNotNull($this->em->find(TimeEntry::class, $entry));
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $absence)->getStatus());
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $foreign)->getStatus());
        self::assertQueuedEmailCount(0);
    }

    /**
     * Keeps the read-only test above complete: every tool that may change data has a call there.
     */
    public function testEveryWritingToolIsCoveredByTheReadOnlyChecks(): void
    {
        $me    = $this->factory->admin();
        $calls = $this->writingCalls($me)['calls'];
        $this->actAs($me);

        $tools   = $this->rpc('tools/list')['result']['tools'];
        $writing = array_column(array_filter($tools, static fn(array $t) => ($t['annotations']['readOnlyHint'] ?? false) !== true), 'name');

        self::assertEqualsCanonicalizing($writing, array_keys($calls));
    }

    public function testRegularUsersCannotCallAnyAdminTool(): void
    {
        $pending = $this->factory->absenceRequest($this->factory->user(), $this->factory->absenceType(), '2026-11-20');
        $this->actAs($this->factory->user());

        foreach ([
            ['admin_list_users', []],
            ['admin_list_pending_absence_requests', []],
            ['admin_approve_absence_request', ['id' => $pending->getId()]],
            ['admin_reject_absence_request', ['id' => $pending->getId(), 'reason' => 'x']],
        ] as [$tool, $arguments]) {
            $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]);
            self::assertArrayNotHasKey('result', $response, $tool);
            self::assertStringContainsString($tool, $response['error']['message'], $tool);
        }

        $this->em->clear();
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $pending->getId())->getStatus());
        self::assertQueuedEmailCount(0);
    }

    public function testRegularUsersCannotNameAnotherUser(): void
    {
        $me    = $this->factory->user();
        $other = $this->factory->user();
        $type  = $this->factory->absenceType();
        $this->actAs($me);

        $calls = [
            ['list_time_entries', []],
            ['create_time_entry', ['start' => '08:00', 'end' => '09:00']],
            ['get_time_report', []],
            ['set_work_location', ['location' => 'anything']],
            ['clear_work_location', []],
            ['get_absence_quotas', []],
            ['list_absence_requests', []],
            ['request_absence', ['type' => $type->getKeyName(), 'startDate' => '2026-11-23']],
            ['list_holidays', []],
        ];
        foreach ($calls as [$tool, $arguments]) {
            self::assertStringContainsString('Nur Admins', $this->toolError($tool, $arguments + ['userId' => $other->getId()]), $tool);
        }
    }

    public function testForeignRecordsAreNotFound(): void
    {
        $me      = $this->factory->user();
        $other   = $this->factory->user();
        $entry   = $this->factory->timeEntry($other, '2026-11-04 08:00', '2026-11-04 12:00');
        $absence = $this->factory->absenceRequest($other, $this->factory->absenceType(), '2026-11-20');
        $this->actAs($me);

        foreach ([
            ['update_time_entry', ['id' => $entry->getId(), 'end' => '12:30']],
            ['delete_time_entry', ['id' => $entry->getId()]],
            ['cancel_absence_request', ['id' => $absence->getId()]],
        ] as [$tool, $arguments]) {
            self::assertStringContainsString('Nicht gefunden', $this->toolError($tool, $arguments), $tool);
        }

        $this->em->clear();
        self::assertSame('12:00', $this->em->find(TimeEntry::class, $entry->getId())->getStoppedAt()->format('H:i'));
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $absence->getId())->getStatus());
    }

    public function testAdminsMayNameAnotherUser(): void
    {
        $other = $this->factory->user();
        $this->factory->timeEntry($other, '2026-11-05 08:00', '2026-11-05 09:00');
        [, $token] = static::getContainer()->get(ApiTokenManager::class)->create($this->factory->admin(), 'x', ApiToken::SCOPE_READ_WRITE, null);
        $this->withBearer($token);
        $this->initialize();

        self::assertSame($other->getId(), $this->callTool('get_time_report', ['userId' => $other->getId()])['userId']);
        self::assertSame($other->getId(), $this->callTool('get_absence_quotas', ['userId' => $other->getId()])['userId']);
        self::assertSame($other->getId(), $this->callTool('list_holidays', ['userId' => $other->getId()])['userId']);
    }

    /**
     * One call per tool that may change data. The read-only check comes first, so every call is refused for that reason
     * (with a read/write token some would fail on other rules, e.g. the timer that is already running).
     *
     * @return array{calls: array<string, array<string,mixed>>, entry: int, absence: int, foreign: int}
     */
    private function writingCalls(User $me): array
    {
        $entry   = $this->factory->timeEntry($me, '2026-11-04 08:00', '2026-11-04 12:00');
        $type    = $this->factory->absenceType();
        $absence = $this->factory->absenceRequest($me, $type, '2026-11-20');
        $foreign = $this->factory->absenceRequest($this->factory->user(), $type, '2026-11-27');
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);

        return [
            'calls' => [
                'start_timer'                   => [],
                'stop_timer'                    => [],
                'create_time_entry'             => ['start' => '13:00', 'end' => '14:00', 'date' => 'yesterday'],
                'update_time_entry'             => ['id' => $entry->getId(), 'end' => '12:30'],
                'delete_time_entry'             => ['id' => $entry->getId()],
                'set_work_location'             => ['location' => 'anything'],
                'clear_work_location'           => [],
                'request_absence'               => ['type' => $type->getKeyName(), 'startDate' => '2026-11-23'],
                'cancel_absence_request'        => ['id' => $absence->getId()],
                'admin_approve_absence_request' => ['id' => $foreign->getId()],
                'admin_reject_absence_request'  => ['id' => $foreign->getId(), 'reason' => 'x'],
            ],
            'entry'   => $entry->getId(),
            'absence' => $absence->getId(),
            'foreign' => $foreign->getId(),
        ];
    }
}
