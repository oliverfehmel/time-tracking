<?php

namespace App\Tests\Repository;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\User;
use App\Repository\AbsenceRequestRepository;
use App\Tests\Support\AppTimeZone;
use App\Tests\Support\DatabaseTestCase;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionProperty;

/**
 * Overlap and range queries of absence requests. Start and end are calendar days (DATE columns); the range tests run
 * ahead of and behind UTC, so a parameter not passed as a DATE shifts a bound by a day in one of them (see
 * {@see AppTimeZone::zonesAroundUtc()}). Fixtures are saved out of order, so a missing ORDER BY shows.
 */
final class AbsenceRequestRepositoryTest extends DatabaseTestCase
{
    use AppTimeZone;

    private AbsenceRequestRepository $repo;
    private User $user;
    private AbsenceType $type;

    protected function setUp(): void
    {
        // the kernel boots in start(), once the test's time zone is set
    }

    private function start(string $zone): void
    {
        self::useAppTimeZone($zone);
        parent::setUp();
        $this->repo = $this->em->getRepository(AbsenceRequest::class);
        $this->user = $this->factory->user();
        $this->type = $this->factory->absenceType();
    }

    #[DataProvider('zonesAroundUtc')]
    public function testRequestsOfAYearIncludeThoseCrossingTheYearBoundary(string $zone): void
    {
        $this->start($zone);
        $outOfYear = $this->request('2026-12-31', '2027-01-04'); // starts on the last day
        $this->request('2027-01-01', '2027-01-01');               // starts the day after
        $inYear    = $this->request('2026-07-01', '2026-07-10');
        $this->request('2025-12-01', '2025-12-31');               // ends the day before
        $intoYear  = $this->request('2025-12-30', '2026-01-01'); // ends on the first day
        $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-07-01');

        self::assertSame([$intoYear, $inYear, $outOfYear], $this->repo->findForUserInYear($this->user, 2026), 'sorted by start');
    }

    public function testPendingApprovalsAreOldestFirst(): void
    {
        $this->start('UTC');
        $newer = $this->request('2026-11-02', createdAt: '2026-10-02 08:00');
        $older = $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-11-01');
        $this->setCreatedAt($older, '2026-10-01 08:00');
        $this->request('2026-11-03', status: AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-11-04', status: AbsenceRequest::STATUS_CANCELLED);

        self::assertSame([$older, $newer], $this->repo->findPendingApprovals());
    }

    public function testProcessedApprovalsAreApprovedOrRejectedLatestDecisionFirst(): void
    {
        $this->start('UTC');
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

    #[DataProvider('zonesAroundUtc')]
    public function testOverlapCheckCountsPendingAndApprovedRequestsWithInclusiveDays(string $zone): void
    {
        $this->start($zone);
        $pending  = $this->request('2026-11-02', '2026-11-05');
        $approved = $this->request('2026-11-09', '2026-11-09', AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-11-05', '2026-11-09', AbsenceRequest::STATUS_REJECTED);
        $this->request('2026-11-06', '2026-11-06', AbsenceRequest::STATUS_CANCELLED);
        $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-11-06');

        $found = $this->repo->findOverlappingApprovedOrPending($this->user, new DateTimeImmutable('2026-11-05'), new DateTimeImmutable('2026-11-09'));
        self::assertEqualsCanonicalizing([$pending->getId(), $approved->getId()], $this->ids($found));

        self::assertSame([], $this->repo->findOverlappingApprovedOrPending($this->user, new DateTimeImmutable('2026-11-06'), new DateTimeImmutable('2026-11-08')));
    }

    #[DataProvider('zonesAroundUtc')]
    public function testApprovedBetweenTakesAnExclusiveEnd(string $zone): void
    {
        $this->start($zone);
        $lastDay       = $this->request('2026-11-30', '2026-12-02', AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-12-01', '2026-12-01', AbsenceRequest::STATUS_APPROVED); // the exclusive end
        $this->request('2026-10-27', '2026-10-31', AbsenceRequest::STATUS_APPROVED); // ends the day before
        $touchingStart = $this->request('2026-10-28', '2026-11-01', AbsenceRequest::STATUS_APPROVED);
        $this->request('2026-11-10', '2026-11-10'); // pending
        $this->factory->absenceRequest($this->factory->user(), $this->type, '2026-11-12', status: AbsenceRequest::STATUS_APPROVED); // another user

        $found = $this->repo->findApprovedForUserBetween($this->user, new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-12-01'));

        self::assertSame([$touchingStart, $lastDay], $found, 'sorted by start');
    }

    #[DataProvider('zonesAroundUtc')]
    public function testMonthOverviewQueryFiltersUsersAndStatuses(string $zone): void
    {
        $this->start($zone);
        $second = $this->factory->user();
        $third  = $this->factory->user();
        $b      = $this->factory->absenceRequest($second, $this->type, '2026-11-30');
        $this->factory->absenceRequest($second, $this->type, '2026-11-10', status: AbsenceRequest::STATUS_REJECTED);
        $this->factory->absenceRequest($second, $this->type, '2026-12-01');
        $this->factory->absenceRequest($third, $this->type, '2026-11-10');
        $b0     = $this->factory->absenceRequest($second, $this->type, '2026-11-05'); // before $a2, but another user
        $a2     = $this->request('2026-11-16', '2026-11-17');
        $this->request('2026-10-26', '2026-10-31', AbsenceRequest::STATUS_APPROVED); // ends the day before
        $a      = $this->request('2026-10-30', '2026-11-01', AbsenceRequest::STATUS_APPROVED); // ends on the first day

        $found = $this->repo->findOverlappingForUsersAndMonth(
            [$this->user->getId(), $second->getId()],
            new DateTimeImmutable('2026-11-01'),
            new DateTimeImmutable('2026-11-30'),
            [AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_PENDING],
        );

        self::assertSame([$a, $a2, $b0, $b], $found, 'by user, then start');
        self::assertSame([], $this->repo->findOverlappingForUsersAndMonth([], new DateTimeImmutable('2026-11-01'), new DateTimeImmutable('2026-11-30'), [AbsenceRequest::STATUS_PENDING]));
    }

    #[DataProvider('zonesAroundUtc')]
    public function testDashboardRangeQueriesTakeAnExclusiveEnd(string $zone): void
    {
        $this->start($zone);
        $vacation = $this->factory->absenceType(name: 'Vacation');
        $sick     = $this->factory->absenceType(name: 'Sick leave');
        $late     = $this->factory->absenceRequest($this->user, $vacation, '2026-11-02', status: AbsenceRequest::STATUS_APPROVED);
        $early    = $this->factory->absenceRequest($this->user, $vacation, '2026-10-31', '2026-11-01', AbsenceRequest::STATUS_APPROVED);
        $sickDay  = $this->factory->absenceRequest($this->user, $sick, '2026-11-30', status: AbsenceRequest::STATUS_APPROVED);
        $this->factory->absenceRequest($this->user, $sick, '2026-12-01', status: AbsenceRequest::STATUS_APPROVED); // the exclusive end
        $this->factory->absenceRequest($this->user, $sick, '2026-11-03'); // pending
        $this->factory->absenceRequest($this->user, $vacation, '2026-10-29', '2026-10-31', AbsenceRequest::STATUS_APPROVED); // ends the day before
        $this->factory->absenceRequest($this->factory->user(), $vacation, '2026-11-10', status: AbsenceRequest::STATUS_APPROVED); // another user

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
