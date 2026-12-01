<?php

namespace App\Mcp\Tool;

use App\Entity\AbsenceRequest;
use App\Entity\AbsenceType;
use App\Entity\Holiday;
use App\Mcp\McpContext;
use App\Repository\AbsenceRequestRepository;
use App\Repository\AbsenceTypeRepository;
use App\Repository\HolidayRepository;
use App\Service\AbsenceDayCalculator;
use App\Service\AbsenceQuotaService;
use App\Service\AbsenceRequestService;
use Doctrine\DBAL\Types\Types;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * Absences (vacation, sick leave, …), quotas and holidays of the caller.
 */
final readonly class AbsenceTools
{
    private const array STATUSES = [AbsenceRequest::STATUS_PENDING, AbsenceRequest::STATUS_APPROVED, AbsenceRequest::STATUS_REJECTED, AbsenceRequest::STATUS_CANCELLED];

    public function __construct(
        private McpContext $context,
        private AbsenceTypeRepository $typeRepo,
        private AbsenceRequestRepository $requestRepo,
        private HolidayRepository $holidayRepo,
        private AbsenceRequestService $service,
        private AbsenceQuotaService $quotaService,
        private AbsenceDayCalculator $dayCalc,
    ) {}

    /**
     * @return array<string,mixed>
     */
    public function request(AbsenceRequest $absence): array
    {
        return array_filter([
            'id'           => $absence->getId(),
            'userId'       => $absence->getRequestedBy()->getId(),
            'userName'     => $absence->getRequestedBy()->getName(),
            'type'         => $absence->getType()->getName(),
            'startDate'    => $absence->getStartDate()->format('Y-m-d'),
            'endDate'      => $absence->getEndDate()->format('Y-m-d'),
            'halfDay'      => $absence->isHalfDay(),
            // chargeable workdays (weekends and holidays excluded, half days 0.5)
            'days'         => $this->dayCalc->countForRequest($absence),
            'status'       => $absence->getStatus(),
            'comment'      => $absence->getComment(),
            'rejectReason' => $absence->getRejectReason(),
        ], static fn(mixed $value) => $value !== null);
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'list_absence_types',
        title: 'Absence types',
        description: 'The absence types that can be requested (e.g. vacation, sick leave), whether they need approval and a quota.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function types(): array
    {
        return ['types' => array_map(static fn(AbsenceType $t) => [
            'id'               => $t->getId(),
            'key'              => $t->getKeyName(),
            'name'             => $t->getName(),
            'requiresApproval' => $t->requiresApproval(),
            'requiresQuota'    => $t->requiresQuota(),
        ], $this->typeRepo->findActiveOrdered())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'get_absence_quotas',
        title: 'Absence quotas',
        description: 'Per absence type of a year: quota, approved and pending days and remaining days (e.g. remaining vacation). '
            . 'Day counts are decimal numbers (0.5 = half day); null quota means unlimited.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function quotas(
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $user = $this->context->targetUser($userId);
        $year ??= (int) $this->context->now()->format('Y');

        return [
            'userId' => $user->getId(),
            'year'   => $year,
            'types'  => array_map(static fn(array $row) => [
                'type'          => $row['type']->getName(),
                'quotaDays'     => $row['quotaDays'],
                'approvedDays'  => (float) $row['usedApprovedDays'],
                'pendingDays'   => (float) $row['usedPendingDays'],
                'remainingDays' => $row['remainingDays'],
            ], $this->quotaService->getQuotaOverview($user, $year)),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'list_absence_requests',
        title: 'List absence requests',
        description: 'Absence requests of a year (newest first) with status pending, approved, rejected or cancelled.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function list(
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
        #[Schema(description: 'Only this status', enum: [...self::STATUSES, null])]
        ?string $status = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $user = $this->context->targetUser($userId);
        $year ??= (int) $this->context->now()->format('Y');
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            throw new ToolCallException($this->context->trans('mcp.error.invalid_status', ['%choices%' => implode(', ', self::STATUSES)]));
        }

        $qb = $this->requestRepo->createQueryBuilder('a')
            ->addSelect('t')->join('a.type', 't')
            ->andWhere('a.requestedBy = :u')->setParameter('u', $user)
            ->andWhere('a.startDate <= :yearEnd')->setParameter('yearEnd', new \DateTimeImmutable(sprintf('%04d-12-31', $year)), Types::DATE_IMMUTABLE)
            ->andWhere('a.endDate >= :yearStart')->setParameter('yearStart', new \DateTimeImmutable(sprintf('%04d-01-01', $year)), Types::DATE_IMMUTABLE)
            ->orderBy('a.startDate', SortDirection::Descending)
            ->addOrderBy('a.id', SortDirection::Descending);
        if ($status !== null) {
            $qb->andWhere('a.status = :status')->setParameter('status', $status);
        }

        return ['userId' => $user->getId(), 'year' => $year, 'requests' => array_map($this->request(...), $qb->getQuery()->getResult())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'request_absence',
        title: 'Request an absence',
        description: 'Requests an absence (e.g. vacation) with the same rules as the app: no overlap with other requests, half days only '
            . 'for a single day and only if enabled, quota. Types without approval are approved immediately, otherwise the admins are '
            . 'notified. Confirm type and dates with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function create(
        #[Schema(description: 'Absence type by name, key or id (see list_absence_types)')]
        string $type,
        #[Schema(description: 'First day, "YYYY-MM-DD"')]
        string $startDate,
        #[Schema(description: 'Last day (inclusive), "YYYY-MM-DD"; default = startDate')]
        ?string $endDate = null,
        #[Schema(description: 'Half day (only for a single day)')]
        bool $halfDay = false,
        ?string $comment = null,
        #[Schema(description: 'Admins only: request for another user\'s id')]
        ?int $userId = null,
    ): array {
        $this->context->assertCanWrite();

        $absence = new AbsenceRequest();
        $absence->setRequestedBy($this->context->targetUser($userId));
        $absence->setType($this->findType($type));
        $absence->setStartDate($this->context->parseDate($startDate));
        $absence->setEndDate($endDate === null || trim($endDate) === '' ? $absence->getStartDate() : $this->context->parseDate($endDate));
        $absence->setHalfDay($halfDay);
        $absence->setComment($comment !== null && trim($comment) !== '' ? mb_substr(trim($comment), 0, 1000) : null);

        $notificationSent = $this->context->run(fn() => $this->service->create($absence));

        return ['request' => $this->request($absence), 'notificationSent' => $notificationSent];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'cancel_absence_request',
        title: 'Cancel an absence request',
        description: 'Cancels a pending or approved absence request (ids from list_absence_requests). Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function cancel(int $id): array
    {
        $this->context->assertCanWrite();
        $absence = $this->context->ensureAccess($this->requestRepo->find($id));

        $this->context->run(fn() => $this->service->cancel($absence));

        return ['request' => $this->request($absence)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'list_holidays',
        title: 'List holidays',
        description: 'Holidays assigned to the user (non-working days that reduce the target time; halfDay = only half the day is off).',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function holidays(
        #[Schema(description: 'First day, "YYYY-MM-DD"; default January 1st of the current year')]
        ?string $from = null,
        #[Schema(description: 'Last day (inclusive), "YYYY-MM-DD"; default December 31st of the year of from')]
        ?string $to = null,
        #[Schema(description: 'Admins only: another user\'s id')]
        ?int $userId = null,
    ): array {
        $user    = $this->context->targetUser($userId);
        $fromDay = $from === null || trim($from) === '' ? $this->context->today()->modify('first day of january this year') : $this->context->parseDate($from);
        $toDay   = $to === null || trim($to) === '' ? $fromDay->modify('last day of december this year') : $this->context->parseDate($to);

        return [
            'userId'   => $user->getId(),
            'holidays' => array_map(static fn(Holiday $h) => [
                'date'    => $h->getDate()->format('Y-m-d'),
                'name'    => $h->getName(),
                'halfDay' => $h->isHalfDay(),
            ], $this->holidayRepo->findForUserBetween($user, $fromDay, $toDay)),
        ];
    }

    private function findType(string $value): AbsenceType
    {
        $needle = mb_strtolower(trim($value));
        $types  = $this->typeRepo->findActiveOrdered();
        foreach ($types as $type) {
            if ((string) $type->getId() === $needle || mb_strtolower($type->getKeyName()) === $needle || mb_strtolower($type->getName()) === $needle) {
                return $type;
            }
        }

        throw new ToolCallException($this->context->trans('mcp.error.unknown_absence_type', [
            '%value%'   => $value,
            '%choices%' => implode(', ', array_map(static fn(AbsenceType $t) => $t->getName(), $types)),
        ]));
    }
}
