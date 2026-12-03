<?php

namespace App\Mcp\Tool;

use App\Mcp\McpContext;
use App\Mcp\RoleAwareRegistry;
use App\Repository\AbsenceRequestRepository;
use App\Service\AbsenceRequestService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;

/**
 * Deciding absence requests (admins only). Like every Admin*Tools class: the tool names start with
 * {@see RoleAwareRegistry::ADMIN_PREFIX}, so regular users do not even see them, and every tool checks the role again.
 */
final readonly class AdminAbsenceRequestTools
{
    public function __construct(
        private McpContext $context,
        private AbsenceRequestRepository $requestRepo,
        private AbsenceRequestService $service,
        private AbsenceTools $absenceTools,
    ) {}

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
