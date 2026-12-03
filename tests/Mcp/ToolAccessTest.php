<?php

namespace App\Tests\Mcp;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\ApiToken;
use App\Entity\Holiday;
use App\Entity\Settings;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\WorkLocationType;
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
        ['calls' => $calls, 'entry' => $entry, 'absence' => $absence, 'foreign' => $foreign, 'other' => $other] = $this->writingCalls($me);
        $counts = $this->counts();
        $this->actAs($me, ApiToken::SCOPE_READ);

        foreach ($calls as $tool => $arguments) {
            self::assertStringContainsString('nur lesen', $this->toolError($tool, $arguments), $tool);
        }

        $this->em->clear();
        self::assertNotNull($this->em->find(TimeEntry::class, $entry));
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $absence)->getStatus());
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $foreign)->getStatus());
        self::assertSame($counts, $this->counts());
        self::assertSame('Unchanged', $this->em->find(User::class, $other)->getName());
        self::assertSame(0, $this->em->getRepository(Settings::class)->findOneBy([])->getAutoPauseAfterSixHours());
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
        $me    = $this->factory->user();
        $admin = $this->factory->admin();
        ['calls' => $writing, 'foreign' => $foreign, 'other' => $other] = $this->writingCalls($admin);
        $calls = array_filter($writing, static fn(string $tool) => str_starts_with($tool, 'admin_'), ARRAY_FILTER_USE_KEY) + [
            'admin_list_users'                    => [],
            'admin_list_pending_absence_requests' => [],
            'admin_list_holidays'                 => [],
            'admin_list_absence_types'            => [],
            'admin_list_absence_quotas'           => [],
            'admin_list_work_location_types'      => [],
            'admin_get_settings'                  => [],
        ];
        $counts = $this->counts();
        // Both tokens before the first request (the kernel reboots between requests)
        [, $myToken] = static::getContainer()->get(ApiTokenManager::class)->create($me, 'x', ApiToken::SCOPE_READ_WRITE, null);

        // Every admin tool is checked here
        $this->actAs($admin);
        self::assertEqualsCanonicalizing(array_values(array_filter($this->toolNames(), static fn(string $t) => str_starts_with($t, 'admin_'))), array_keys($calls));

        $this->withBearer($myToken);
        $this->initialize();
        foreach ($calls as $tool => $arguments) {
            $response = $this->rpc('tools/call', ['name' => $tool, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]);
            self::assertArrayNotHasKey('result', $response, $tool);
            self::assertStringContainsString($tool, $response['error']['message'], $tool);
        }

        $this->em->clear();
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $foreign)->getStatus());
        self::assertSame($counts, $this->counts());
        self::assertSame('Unchanged', $this->em->find(User::class, $other)->getName());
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
     * @return array{calls: array<string, array<string,mixed>>, entry: int, absence: int, foreign: int, other: int}
     */
    private function writingCalls(User $me): array
    {
        $entry    = $this->factory->timeEntry($me, '2026-11-04 08:00', '2026-11-04 12:00');
        $type     = $this->factory->absenceType();
        $absence  = $this->factory->absenceRequest($me, $type, '2026-11-20');
        $other    = $this->factory->user(name: 'Unchanged');
        $foreign  = $this->factory->absenceRequest($other, $type, '2026-11-27');
        $holiday  = $this->factory->holiday('2026-12-24', [$other]);
        $location = $this->factory->workLocationType();
        $this->factory->quota($other, $type, 2026, 10.0);
        $this->factory->settings(['autoPauseAfterSixHours' => 0]);
        $this->factory->timeEntry($me, '2026-11-05 08:00', null);

        return [
            'calls' => [
                'start_timer'                     => [],
                'stop_timer'                      => [],
                'create_time_entry'               => ['start' => '13:00', 'end' => '14:00', 'date' => 'yesterday'],
                'update_time_entry'               => ['id' => $entry->getId(), 'end' => '12:30'],
                'delete_time_entry'               => ['id' => $entry->getId()],
                'set_work_location'               => ['location' => 'anything'],
                'clear_work_location'             => [],
                'request_absence'                 => ['type' => $type->getKeyName(), 'startDate' => '2026-11-23'],
                'cancel_absence_request'          => ['id' => $absence->getId()],
                'admin_approve_absence_request'   => ['id' => $foreign->getId()],
                'admin_reject_absence_request'    => ['id' => $foreign->getId(), 'reason' => 'x'],
                'admin_create_user'               => ['email' => 'new@example.test', 'name' => 'New', 'password' => 'secret123', 'dailyWorkMinutes' => 480],
                'admin_update_user'               => ['userId' => $other->getId(), 'name' => 'Changed'],
                'admin_delete_user'               => ['userId' => $other->getId()],
                'admin_create_holiday'            => ['name' => 'New', 'date' => '2026-12-31'],
                'admin_update_holiday'            => ['id' => $holiday->getId(), 'name' => 'Changed'],
                'admin_delete_holiday'            => ['id' => $holiday->getId()],
                'admin_create_absence_type'       => ['name' => 'New', 'key' => 'new_type'],
                'admin_update_absence_type'       => ['type' => $type->getKeyName(), 'name' => 'Changed'],
                'admin_set_absence_quota'         => ['userId' => $other->getId(), 'type' => $type->getKeyName(), 'quotaDays' => 5],
                'admin_remove_absence_quota'      => ['userId' => $other->getId(), 'type' => $type->getKeyName()],
                'admin_create_work_location_type' => ['name' => 'New', 'key' => 'new_location'],
                'admin_update_work_location_type' => ['type' => $location->getKeyName(), 'name' => 'Changed'],
                'admin_update_settings'           => ['autoPauseAfterSixHours' => 30],
                'admin_upload_logo'               => ['content' => base64_encode('not checked before the scope')],
            ],
            'entry'   => $entry->getId(),
            'absence' => $absence->getId(),
            'foreign' => $foreign->getId(),
            'other'   => $other->getId(),
        ];
    }

    /**
     * @return array<string,int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach ([User::class, Holiday::class, AbsenceType::class, AbsenceQuota::class, WorkLocationType::class] as $class) {
            $counts[$class] = $this->em->getRepository($class)->count();
        }

        return $counts;
    }
}
