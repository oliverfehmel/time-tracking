<?php

namespace App\Tests\Repository;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Repository\AbsenceRequestRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use ReflectionProperty;

/**
 * Overlap and range queries of absence requests. Start and end are calendar days (DATE columns); the tests run in a
 * zone ahead of UTC, where local midnight is the previous UTC day — a parameter not passed as a DATE would shift
 * the range by a day.
 */
final class AbsenceRequestRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private AbsenceRequestRepository $repo;
    private User $user;
    private AbsenceType $type;

    protected function setUp(): void
    {
        self::useAppTimeZone('Pacific/Auckland');
        parent::setUp();
        $this->repo = $this->em->getRepository(AbsenceRequest::class);
        $this->user = $this->factory->user();
        $this->type = $this->factory->absenceType();
    }

    public function testRequestsOfAYearIncludeThoseCrossingTheYearBoundary(): void
    {
        $intoYear  = $this->request('2025-12-29', '2026-01-02');
        $inYear    = $this->request('2026-07-01', '2026-07-10');
        $outOfYear = $this->request('2026-12-31', '2027-01-04');
        $this->request('2025-12-01', '2025-12-31');
        $this->request('2027-01-01', '2027-01-01');
        $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-07-01');

        self::assertSame([$intoYear, $inYear, $outOfYear], $this->repo->findForUserInYear($this->user, 2026));
    }

    public function testPendingApprovalsAreOldestFirst(): void
    {
        $newer = $this->request('2026-11-02', createdAt: '2026-10-02 08:00');
        $older = $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-11-01');
        $this->setCreatedAt($older, '2026-10-01 08:00');
        $this->request('2026-11-03', status: AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-11-04', status: AbsenceRequest::STATUS_CANCELLED);

        self::assertSame([$older, $newer], $this->repo->findPendingApprovals());
    }

    public function testProcessedApprovalsAreApprovedOrRejectedLatestDecisionFirst(): void
    {
        $admin    = $this->factory->admin();
        $approved = $this->request('2026-11-02');
        $approved->approve($admin);
        $this->setApprovedAt($approved, '2026-10-05 08:00');
        $rejected = $this->request('2026-11-03');
        $rejected->reject($admin, 'Team event');
        $this->setApprovedAt($rejected, '2026-10-06 08:00');
        $this->request('2026-11-04');
        $this->request('2026-11-05', status: AbsenceRequest::STATUS_CANCELLED);

        self::assertSame([$rejected, $approved], $this->repo->findProcessedApprovals());
    }

    public function testOverlapCheckCountsPendingAndApprovedRequestsWithInclusiveDays(): void
    {
        $pending  = $this->request('2026-11-02', '2026-11-05');
        $approved = $this->request('2026-11-09', '2026-11-09', AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-11-05', '2026-11-09', AbsenceRequest::STATUS_REJECTED);
        $this->request('2026-11-06', '2026-11-06', AbsenceRequest::STATUS_CANCELLED);
        $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-11-06');

        $found = $this->repo->findOverlappingApprovedOrPending($this->user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-09'));
        self::assertEqualsCanonicalizing([$pending->getId(), $approved->getId()], $this->ids($found));

        self::assertSame([], $this->repo->findOverlappingApprovedOrPending($this->user, new DateTimeImmutable('2026-11-06'), new DateTimeImmutable('2026-11-08')));
    }

    public function testApprovedBetweenTakesAnExclusiveEnd(): void
    {
        $touchingStart = $this->request('2026-10-28', '2026-11-01', AbsenceRequest::STATUS_APPROVED);
        $lastDay       = $this->request('2026-11-30', '2026-12-02', AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-12-01', '2026-12-01', AbsenceRequest::STATUS_APPROVED); // the exclusive end
        $this->request('2026-11-10', '2026-11-10'); // pending

        $found = $this->repo->findApprovedForUserBetween($this->user, new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01'));

        self::assertSame([$touchingStart, $lastDay], $found);
    }

    public function testMonthOverviewQueryFiltersUsersAndStatuses(): void
    {
        $second = $this->factory->user();
        $third  = $this->factory->user();
        $a      = $this->request('2026-10-30', '2026-11-02', AbsenceRequest::STATUS_APPROVED);
        $b      = $this->factory->absenceRequest($second, $this->type, '2026-11-30');
        $this->factory->absenceRequest($second, $this->type, '2026-11-10', status: AbsenceRequest::STATUS_REJECTED);
        $this->factory->absenceRequest($second, $this->type, '2026-12-01');
        $this->factory->absenceRequest($third, $this->type, '2026-11-10');

        $found = $this->repo->findOverlappingForUsersAndMonth(
            [$this->user->getId(), $second->getId()],
            new DateTimeImmutable('2026-11-01'),
            new DateTimeImmutable('2026-11-30'),
            [AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING],
        );

        self::assertSame([$a, $b], $found);
        self::assertSame([], $this->repo->findOverlappingForUsersAndMonth([], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'), [AbsenceRequest::STATUS_PENDING]));
    }

    public function testDashboardRangeQueriesTakeAnExclusiveEnd(): void
    {
        $vacation = $this->factory->absenceType(name: 'Vacation');
        $sick     = $this->factory->absenceType(name: 'Sick leave');
        $late     = $this->factory->absenceRequest($this->user, $vacation, '2026-11-02', status: AbsenceRequest::STATUS_APPROVED);
        $early    = $this->factory->absenceRequest($this->user, $vacation, '2026-10-31', '2026-11-01', AbsenceRequest::STATUS_APPROVED);
        $sickDay  = $this->factory->absenceRequest($this->user, $sick, '2026-11-30', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($this->user, $sick, '2026-12-01', status: AbsenceRequest::STATUS_APPROVED); // the exclusive end
        $this->factory->absenceRequest($this->user, $sick, '2026-11-03'); // pending

        $from = new DateTimeImmutable('2026-11-01');
        $to   = new DateTimeImmutable('2026-12-01');

        self::assertSame([$sickDay, $early, $late], $this->repo->findForUserOverlappingRangeWithStatuses($this->user, $from, $to, [AbsenceRequest::STATUS_APPROVED]), 'by type name, then start');
        self::assertSame([$early, $late, $sickDay], $this->repo->findForUserOverlappingRangeAllTypes($this->user, $from, $to, [AbsenceRequest::STATUS_APPROVED]), 'by start');
    }

    private function request(string $start, ?string $end = null, string $status = AbsenceRequest::STATUS_PENDING, ?string $createdAt = null): AbsenceRequest
    {
        $request = $this->factory->absenceRequest($this->user, $this->type, $start, $end, $status);
        if ($createdAt !== null) {
            $this->setCreatedAt($request, $createdAt);
        }

        return $request;
    }

    private function setCreatedAt(AbsenceRequest $request, string $at): void
    {
        new ReflectionProperty(AbsenceRequest::class, 'createdAt')->setValue($request, new DateTimeImmutable($at));
        $this->em->flush();
    }

    private function setApprovedAt(AbsenceRequest $request, string $at): void
    {
        new ReflectionProperty(AbsenceRequest::class, 'approvedAt')->setValue($request, new DateTimeImmutable($at));
        $this->em->flush();
    }

    /**
     * @param AbsenceRequest[] $requests
     * @return int[]
     */
    private function ids(array $requests): array
    {
        return array_map(static fn(AbsenceRequest $r) => $r->getId(), $requests);
    }
}
