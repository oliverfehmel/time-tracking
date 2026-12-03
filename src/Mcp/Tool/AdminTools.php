<?php

namespace App\Mcp\Tool;

use App\Entity\User;
use App\Mcp\McpContext;
use App\Mcp\RoleAwareRegistry;
use App\Repository\AbsenceRequestRepository;
use App\Repository\UserRepository;
use App\Service\AbsenceRequestService;
use App\Service\UserTimeZone;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * Admin-only tools. Their names start with {@see RoleAwareRegistry::ADMIN_PREFIX}, so regular users do not even see
 * them; every tool checks the role again.
 */
final readonly class AdminTools
{
    public function __construct(
        private McpContext $context,
        private UserRepository $userRepo,
        private AbsenceRequestRepository $requestRepo,
        private AbsenceRequestService $service,
        private AbsenceTools $absenceTools,
        private UserTimeZone $userTimeZone,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_users',
        title: 'List users (admin)',
        description: 'All users with id, name, email, admin flag, daily target minutes, time zone, and the start date (e.g. the first working day; null = 1 January, with carry-over the first time entry, at the latest today) and opening value (only with carry-over) of their overtime balance. Use the ids as userId in the other tools; their times are then in that user\'s time zone.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function users(): array
    {
        $this->context->assertAdmin();

        $users = $this->userRepo->createQueryBuilder('u')
            ->orderBy('u.name', SortDirection::Ascending)
            ->addOrderBy('u.id', SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        return ['users' => array_map(fn(User $u) => [
            'id'               => $u->getId(),
            'name'             => $u->getName(),
            'email'            => $u->getEmail(),
            'admin'            => in_array('ROLE_ADMIN', $u->getRoles(), true),
            'dailyWorkMinutes' => $u->getDailyWorkMinutes(),
            'timeZone'         => $this->userTimeZone->zoneOf($u),
            'balanceStartDate' => $u->getBalanceStartDate()?->format('Y-m-d'),
            'openingBalance'   => $this->context->signedDuration($u->getOpeningBalanceMinutes() * 60),
        ], $users)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_pending_absence_requests',
        title: 'Pending absence requests (admin)',
        description: 'All absence requests waiting for a decision, oldest first.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function pending(): array
    {
        $this->context->assertAdmin();

        return ['requests' => array_map($this->absenceTools->request(...), $this->requestRepo->findPendingApprovals())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_approve_absence_request',
        title: 'Approve an absence request (admin)',
        description: 'Approves a pending absence request; the requester is notified by mail. Admins cannot decide their own requests. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function approve(int $id): array
    {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $absence = $this->context->ensureAccess($this->requestRepo->find($id));
        $admin   = $this->context->user();

        $sent = $this->context->run(fn() => $this->service->approve($absence, $admin));

        return ['request' => $this->absenceTools->request($absence), 'notificationSent' => $sent];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_reject_absence_request',
        title: 'Reject an absence request (admin)',
        description: 'Rejects a pending absence request with a reason; the requester is notified by mail. Admins cannot decide their own requests. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
    )]
    public function reject(
        int $id,
        #[Schema(description: 'Reason shown to the requester', minLength: 1, maxLength: 1000)]
        string $reason,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $absence = $this->context->ensureAccess($this->requestRepo->find($id));
        $admin   = $this->context->user();

        $sent = $this->context->run(fn() => $this->service->reject($absence, $admin, trim($reason)));

        return ['request' => $this->absenceTools->request($absence), 'notificationSent' => $sent];
    }
}
