<?php

namespace App\Tests\Api;

use App\Entity\AbsenceQuota;
use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\ApiToken;
use App\Entity\Holiday;
use App\Entity\TimeEntry;
use App\Entity\User;
use App\Entity\WorkLocation;
use App\Tests\Support\ApiTestCase;

/**
 * A read-only token is rejected on every writing endpoint — also for admins, and with requests that would succeed
 * with a read/write token — and nothing changes.
 */
final class ReadOnlyTokenTest extends ApiTestCase
{
    public function testEveryWritingEndpointRejectsAReadOnlyToken(): void
    {
        self::mockTime('2026-11-05 10:00:00');
        $admin     = $this->factory->admin();
        $user      = $this->factory->user(name: 'Unchanged');
        $free      = $this->factory->user();
        $type      = $this->factory->absenceType(name: 'Unchanged type');
        $quota     = $this->factory->quota($user, $type, 2030, 10.0);
        $pending   = $this->factory->absenceRequest($user, $type, '2030-03-04');
        $holiday   = $this->factory->holiday('2030-01-06', [$user], name: 'Unchanged holiday');
        $entry     = $this->factory->timeEntry($user, '2026-11-04 08:00', '2026-11-04 12:00');
        $timer     = $this->factory->timeEntry($admin, '2026-11-05 08:00', null);
        $location  = $this->factory->workLocation($user, '2026-11-03', $this->factory->workLocationType());
        $otherType = $this->factory->workLocationType();
        $counts    = $this->counts();
        $this->actAs($admin, ApiToken::SCOPE_READ);

        $u    = $user->getId();
        $calls = [
            'api_v1_absence_quotas_set'       => ['PUT', "/api/v1/users/$u/absence-quotas/2030/{$type->getId()}", ['quotaDays' => 5]],
            'api_v1_absence_quotas_delete'    => ['DELETE', "/api/v1/users/$u/absence-quotas/2030/{$type->getId()}", null],
            'api_v1_absence_requests_create'  => ['POST', '/api/v1/absence-requests', ['typeId' => $type->getId(), 'startDate' => '2030-05-06', 'userId' => $u]],
            'api_v1_absence_requests_cancel'  => ['POST', "/api/v1/absence-requests/{$pending->getId()}/cancel", null],
            'api_v1_absence_requests_approve' => ['POST', "/api/v1/absence-requests/{$pending->getId()}/approve", null],
            'api_v1_absence_requests_reject'  => ['POST', "/api/v1/absence-requests/{$pending->getId()}/reject", ['reason' => 'No']],
            'api_v1_absence_types_create'     => ['POST', '/api/v1/absence-types', ['name' => 'New', 'key' => 'read_only_new']],
            'api_v1_absence_types_update'     => ['PATCH', "/api/v1/absence-types/{$type->getId()}", ['name' => 'Changed']],
            'api_v1_holidays_create'          => ['POST', '/api/v1/holidays', ['name' => 'New', 'date' => '2030-12-26']],
            'api_v1_holidays_update'          => ['PATCH', "/api/v1/holidays/{$holiday->getId()}", ['name' => 'Changed']],
            'api_v1_holidays_delete'          => ['DELETE', "/api/v1/holidays/{$holiday->getId()}", null],
            'api_v1_time_entries_create'      => ['POST', '/api/v1/time-entries', ['startedAt' => '2026-11-04T13:00:00+00:00', 'stoppedAt' => '2026-11-04T14:00:00+00:00', 'userId' => $u]],
            'api_v1_time_entries_update'      => ['PATCH', "/api/v1/time-entries/{$entry->getId()}", ['stoppedAt' => '2026-11-04T12:30:00+00:00']],
            'api_v1_time_entries_delete'      => ['DELETE', "/api/v1/time-entries/{$entry->getId()}", null],
            'api_v1_timer_start'              => ['POST', '/api/v1/timer/start', null],
            'api_v1_timer_stop'               => ['POST', '/api/v1/timer/stop', null],
            'api_v1_users_create'             => ['POST', '/api/v1/users', ['email' => 'new@example.test', 'name' => 'New', 'password' => 'secret123']],
            'api_v1_users_update'             => ['PATCH', "/api/v1/users/$u", ['name' => 'Changed']],
            'api_v1_users_delete'             => ['DELETE', "/api/v1/users/{$free->getId()}", null],
            'api_v1_work_locations_set'       => ['PUT', "/api/v1/users/$u/work-locations/2026-11-03", ['locationTypeId' => $otherType->getId()]],
            'api_v1_work_locations_clear'     => ['DELETE', "/api/v1/users/$u/work-locations/2026-11-03", null],
        ];
        self::assertEqualsCanonicalizing(self::writingRoutes(), array_keys($calls), 'every writing route is checked here');

        foreach ($calls as $route => [$method, $uri, $json]) {
            $body = $this->api($method, $uri, $json);
            self::assertSame(403, $this->lastResponse()->getStatusCode(), $route);
            self::assertSame('read_only_token', $body['code'], $route);
        }

        $this->em->clear();
        self::assertSame($counts, $this->counts());
        self::assertSame('Unchanged', $this->em->find(User::class, $u)->getName());
        self::assertSame('Unchanged type', $this->em->find(AbsenceType::class, $type->getId())->getName());
        self::assertSame(10.0, $this->em->find(AbsenceQuota::class, $quota->getId())->getQuotaDays());
        self::assertSame(AbsenceRequest::STATUS_PENDING, $this->em->find(AbsenceRequest::class, $pending->getId())->getStatus());
        self::assertSame('Unchanged holiday', $this->em->find(Holiday::class, $holiday->getId())->getName());
        self::assertSame('12:00', $this->em->find(TimeEntry::class, $entry->getId())->getStoppedAt()->format('H:i'));
        self::assertNull($this->em->find(TimeEntry::class, $timer->getId())->getStoppedAt());
        self::assertNotSame($otherType->getId(), $this->em->find(WorkLocation::class, $location->getId())->getLocationType()->getId());
        self::assertQueuedEmailCount(0);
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
        foreach ([User::class, AbsenceType::class, AbsenceQuota::class, AbsenceRequest::class, Holiday::class, TimeEntry::class, WorkLocation::class] as $class) {
            $counts[$class] = $this->em->getRepository($class)->count();
        }

        return $counts;
    }
}
