<?php

namespace App\Tests\Api;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\ApiToken;
use App\Entity\Holiday;
use App\Entity\Settings;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\WorkLocation;
use App\Entity\WorkLocationType;
use App\Tests\Service\SettingsAdminServiceTest;
use App\Tests\Support\ApiTestCase;
use App\Tests\Support\RemovesBrandingFiles;

/**
 * A read-only token is rejected on every writing endpoint — also for admins — and nothing changes. The same requests
 * pass the scope check with a read/write token, so the rejection really comes from the token's scope.
 */
final class ReadOnlyTokenTest extends ApiTestCase
{
    use RemovesBrandingFiles;

    public function testEveryWritingEndpointRejectsAReadOnlyToken(): void
    {
        ['calls' => $calls, 'records' => $records] = $this->scenario(ApiToken::SCOPE_READ);
        $counts = $this->counts();
        self::assertEqualsCanonicalizing(self::writingRoutes(), array_keys($calls), 'every writing route is checked here');

        foreach ($calls as $route => $call) {
            $body = $this->send($call);
            self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), 'the request reached ' . $route);
            self::assertSame(403, $this->lastResponse()->getStatusCode(), $route);
            self::assertSame('read_only_token', $body['code'], $route);
            // The kernel reboots before every request: mails must be checked per request
            self::assertQueuedEmailCount(0, message: $route);
        }

        $this->em->clear();
        self::assertSame($counts, $this->counts());
        self::assertSame('Unchanged', $this->em->find(User::class, $records['user'])->getName());
        self::assertSame('Unchanged type', $this->em->find(AbsenceType::class, $records['type'])->getName());
        self::assertSame(10.0, $this->em->find(AbsenceQuota::class, $records['quota'])->getQuotaDays());
        foreach (['pending', 'toCancel', 'toReject'] as $request) {
            self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $records[$request])->getStatus(), $request);
        }
        self::assertSame('Unchanged holiday', $this->em->find(Holiday::class, $records['holiday'])->getName());
        self::assertSame('12:00', $this->em->find(TimeEntry::class, $records['entry'])->getStoppedAt()->format('H:i'));
        self::assertNull($this->em->find(TimeEntry::class, $records['timer'])->getStoppedAt());
        self::assertNotSame($records['otherType'], $this->em->find(WorkLocation::class, $records['location'])->getLocationType()->getId());
        self::assertSame('Unchanged location', $this->em->find(WorkLocationType::class, $records['otherType'])->getName());
        $settings = $this->em->getRepository(Settings::class)->findOneBy([]);
        self::assertSame(0, $settings->getAutoPauseAfterSixHours());
        self::assertNull($settings->getLogoFilename());
    }

    public function testTheSameRequestsPassTheScopeCheckWithAReadWriteToken(): void
    {
        ['calls' => $calls] = $this->scenario(ApiToken::SCOPE_READ_WRITE);

        foreach ($calls as $route => $call) {
            $body = $this->send($call);
            self::assertSame($route, $this->client->getRequest()->attributes->get('_route'), 'the request reached ' . $route);
            self::assertLessThan(400, $this->lastResponse()->getStatusCode(), $route . ': ' . json_encode($body));
        }
    }

    /**
     * One request per writing route, each of which succeeds with a read/write token when run in this order. The timer
     * is started by a user without a running timer, everything else is done by an admin.
     *
     * @return array{calls: array<string, array{0: string, 1: string, 2: ?array<string,mixed>, 3: string, 4?: string}>, records: array<string,int>}
     */
    private function scenario(string $scope): array
    {
        self::mockTime('2026-11-05 10:00:00');
        $admin     = $this->factory->admin();
        $user      = $this->factory->user(name: 'Unchanged');
        $free      = $this->factory->user();
        $type      = $this->factory->absenceType(name: 'Unchanged type');
        $quota     = $this->factory->quota($user, $type, 2030, 10.0);
        $pending   = $this->factory->absenceRequest($user, $type, '2030-03-04');
        $toCancel  = $this->factory->absenceRequest($user, $type, '2030-03-11');
        $toReject  = $this->factory->absenceRequest($user, $type, '2030-03-18');
        $holiday   = $this->factory->holiday('2030-01-06', [$user], name: 'Unchanged holiday');
        $entry     = $this->factory->timeEntry($user, '2026-11-04 08:00', '2026-11-04 12:00');
        $timer     = $this->factory->timeEntry($admin, '2026-11-05 08:00', null);
        $location  = $this->factory->workLocation($user, '2026-11-03', $this->factory->workLocationType());
        $otherType = $this->factory->workLocationType();
        $otherType->setName('Unchanged location');
        $this->factory->settings(['autoPauseAfterSixHours' => 0]);
        // Tokens before the first request (the kernel reboots between requests)
        $adminToken = $this->tokenFor($admin, $scope);
        $userToken  = $this->tokenFor($user, $scope);

        $u     = $user->getId();
        $calls = [
            'api_v1_absence_quotas_set'         => ['PUT', "/api/v1/users/$u/absence-quotas/2030/{$type->getId()}", ['quotaDays' => 5], $adminToken],
            'api_v1_absence_quotas_delete'      => ['DELETE', "/api/v1/users/$u/absence-quotas/2030/{$type->getId()}", null, $adminToken],
            'api_v1_absence_requests_create'    => ['POST', '/api/v1/absence-requests', ['typeId' => $type->getId(), 'startDate' => '2030-05-06', 'userId' => $u], $adminToken],
            'api_v1_absence_requests_cancel'    => ['POST', "/api/v1/absence-requests/{$toCancel->getId()}/cancel", null, $adminToken],
            'api_v1_absence_requests_approve'   => ['POST', "/api/v1/absence-requests/{$pending->getId()}/approve", null, $adminToken],
            'api_v1_absence_requests_reject'    => ['POST', "/api/v1/absence-requests/{$toReject->getId()}/reject", ['reason' => 'No'], $adminToken],
            'api_v1_absence_types_create'       => ['POST', '/api/v1/absence-types', ['name' => 'New', 'key' => 'read_only_new'], $adminToken],
            'api_v1_absence_types_update'       => ['PATCH', "/api/v1/absence-types/{$type->getId()}", ['name' => 'Changed'], $adminToken],
            'api_v1_holidays_create'            => ['POST', '/api/v1/holidays', ['name' => 'New', 'date' => '2030-12-26'], $adminToken],
            'api_v1_holidays_update'            => ['PATCH', "/api/v1/holidays/{$holiday->getId()}", ['name' => 'Changed'], $adminToken],
            'api_v1_holidays_delete'            => ['DELETE', "/api/v1/holidays/{$holiday->getId()}", null, $adminToken],
            'api_v1_time_entries_create'        => ['POST', '/api/v1/time-entries', ['startedAt' => '2026-11-04T13:00:00+00:00', 'stoppedAt' => '2026-11-04T14:00:00+00:00', 'userId' => $u], $adminToken],
            'api_v1_time_entries_update'        => ['PATCH', "/api/v1/time-entries/{$entry->getId()}", ['stoppedAt' => '2026-11-04T12:30:00+00:00'], $adminToken],
            'api_v1_time_entries_delete'        => ['DELETE', "/api/v1/time-entries/{$entry->getId()}", null, $adminToken],
            'api_v1_timer_start'                => ['POST', '/api/v1/timer/start', null, $userToken],
            'api_v1_timer_stop'                 => ['POST', '/api/v1/timer/stop', null, $adminToken],
            'api_v1_users_create'               => ['POST', '/api/v1/users', ['email' => 'new@example.test', 'name' => 'New', 'password' => 'secret123'], $adminToken],
            'api_v1_users_update'               => ['PATCH', "/api/v1/users/$u", ['name' => 'Changed'], $adminToken],
            'api_v1_users_delete'               => ['DELETE', "/api/v1/users/{$free->getId()}", null, $adminToken],
            'api_v1_work_locations_set'         => ['PUT', "/api/v1/users/$u/work-locations/2026-11-03", ['locationTypeId' => $otherType->getId()], $adminToken],
            'api_v1_work_locations_clear'       => ['DELETE', "/api/v1/users/$u/work-locations/2026-11-03", null, $adminToken],
            'api_v1_work_location_types_create' => ['POST', '/api/v1/work-location-types', ['name' => 'New location', 'key' => 'read_only_new'], $adminToken],
            'api_v1_work_location_types_update' => ['PATCH', "/api/v1/work-location-types/{$otherType->getId()}", ['name' => 'Changed'], $adminToken],
            'api_v1_settings_update'            => ['PATCH', '/api/v1/settings', ['autoPauseAfterSixHours' => 30], $adminToken],
            // [4]: a raw body (the image) instead of JSON
            'api_v1_settings_logo'              => ['PUT', '/api/v1/settings/logo', null, $adminToken, SettingsAdminServiceTest::png()],
        ];

        return [
            'calls'   => $calls,
            'records' => [
                'user'      => $u,
                'type'      => $type->getId(),
                'quota'     => $quota->getId(),
                'pending'   => $pending->getId(),
                'toCancel'  => $toCancel->getId(),
                'toReject'  => $toReject->getId(),
                'holiday'   => $holiday->getId(),
                'entry'     => $entry->getId(),
                'timer'     => $timer->getId(),
                'location'  => $location->getId(),
                'otherType' => $otherType->getId(),
            ],
        ];
    }

    /**
     * @param array{0: string, 1: string, 2: ?array<string,mixed>, 3: string, 4?: string} $call
     * @return array<string,mixed>|null
     */
    private function send(array $call): ?array
    {
        $this->withToken($call[3]);

        return isset($call[4]) ? $this->apiRaw($call[0], $call[1], $call[4], 'image/png') : $this->api($call[0], $call[1], $call[2]);
    }

    /**
     * @return list<string>
     */
    private static function writingRoutes(): array
    {
        $routes = [];
        foreach (static::getContainer()->get('router')->getRouteCollection()->all() as $name => $route) {
            if (str_starts_with($route->getPath(), '/api/v1') && array_diff($route->getMethods(), ['GET', 'HEAD']) !== []) {
                $routes[] = $name;
            }
        }

        return $routes;
    }

    /**
     * @return array<string,int>
     */
    private function counts(): array
    {
        $counts = [];
        foreach ([User::class, AbsenceType::class, AbsenceQuota::class, AbsenceRequest::class, Holiday::class, TimeEntry::class, WorkLocation::class, WorkLocationType::class] as $class) {
            $counts[$class] = $this->em->getRepository($class)->count();
        }

        return $counts;
    }
}
