<?php

namespace App\Mcp\Tool;

use App\Api\Dto\AbsenceTypeInput;
use App\Api\Dto\QuotaInput;
use App\Entity\AbsenceQuota;
use App\Entity\AbsenceType;
use App\Mcp\McpContext;
use App\Repository\AbsenceQuotaRepository;
use App\Repository\AbsenceTypeRepository;
use App\Repository\UserRepository;
use App\Service\AbsenceTypeAdminService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * Absence types and the individual quotas of users (admins only): the same rules as the admin UI and the REST API.
 */
final readonly class AdminAbsenceTypeTools
{
    public function __construct(
        private McpContext $context,
        private AbsenceTypeRepository $typeRepo,
        private AbsenceQuotaRepository $quotaRepo,
        private UserRepository $userRepo,
        private AbsenceTypeAdminService $service,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_absence_types',
        title: 'List all absence types (admin)',
        description: 'All absence types, also inactive ones, with their settings: approval, quota, default yearly quota (null = unlimited) and whether requests may exceed it.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function types(): array
    {
        $this->context->assertAdmin();

        return ['types' => array_map($this->type(...), $this->allTypes())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_create_absence_type',
        title: 'Create an absence type (admin)',
        description: 'Creates an absence type users can request, e.g. "Education". Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function createType(
        string $name,
        #[Schema(description: 'Unique key: lowercase letters, digits, "_" and "-", e.g. "education"')]
        string $key,
        #[Schema(description: 'Requests need an admin\'s approval (otherwise they are approved immediately)')]
        bool $requiresApproval = true,
        #[Schema(description: 'Requested days count against a yearly quota')]
        bool $requiresQuota = true,
        #[Schema(description: 'Default yearly quota in days (0.5 steps while half days are enabled), or "unlimited"')]
        float|string $defaultYearlyQuotaDays = 'unlimited',
        #[Schema(description: 'Requests may exceed the quota')]
        bool $allowOverLimit = false,
        #[Schema(description: 'Users can request it')]
        bool $active = true,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $input = new AbsenceTypeInput();
        McpContext::overlay($input, [
            'name'             => $name,
            'key'              => trim($key),
            'requiresApproval' => $requiresApproval,
            'requiresQuota'    => $requiresQuota,
            'allowOverLimit'   => $allowOverLimit,
            'active'           => $active,
        ]);
        $input->defaultYearlyQuotaDays = $this->context->parseQuotaDays($defaultYearlyQuotaDays);
        $this->context->validate($input);

        $type = new AbsenceType();
        $this->context->run(fn() => $this->service->save($type, $input));

        return ['type' => $this->type($type)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_update_absence_type',
        title: 'Update an absence type (admin)',
        description: 'Changes the given settings of an absence type; omitted ones stay as they are. Types cannot be deleted: set active '
            . 'to false so users can no longer request it (existing requests stay). Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function updateType(
        #[Schema(description: 'Absence type by name, key or id (see admin_list_absence_types)')]
        string $type,
        ?string $name = null,
        #[Schema(description: 'Unique key: lowercase letters, digits, "_" and "-"')]
        ?string $key = null,
        ?bool $requiresApproval = null,
        ?bool $requiresQuota = null,
        #[Schema(description: 'Default yearly quota in days (0.5 steps while half days are enabled), or "unlimited"')]
        float|string|null $defaultYearlyQuotaDays = null,
        ?bool $allowOverLimit = null,
        #[Schema(description: 'false = users can no longer request it')]
        ?bool $active = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $absenceType = $this->findType($type);

        $input = AbsenceTypeInput::fromType($absenceType);
        $given = McpContext::overlay($input, [
            'name'             => $name,
            'key'              => $key === null ? null : trim($key),
            'requiresApproval' => $requiresApproval,
            'requiresQuota'    => $requiresQuota,
            'allowOverLimit'   => $allowOverLimit,
            'active'           => $active,
        ]);
        if ($defaultYearlyQuotaDays !== null) {
            $input->defaultYearlyQuotaDays = $this->context->parseQuotaDays($defaultYearlyQuotaDays);
            $given[]                       = 'defaultYearlyQuotaDays';
        }
        $this->context->validate($input, $given);

        $this->context->run(fn() => $this->service->save($absenceType, $input));

        return ['type' => $this->type($absenceType)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_absence_quotas',
        title: 'Individual absence quotas (admin)',
        description: 'The individual quotas of a year that override the type defaults (e.g. 28 vacation days for one user). '
            . 'For the days a user has left, use get_absence_quotas with their userId.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function quotas(
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
        #[Schema(description: 'Only this user id')]
        ?int $userId = null,
    ): array {
        $this->context->assertAdmin();
        $year ??= (int) $this->context->now()->format('Y');

        $qb = $this->quotaRepo->createQueryBuilder('q')
            ->addSelect('u', 't')->join('q.user', 'u')->join('q.type', 't')
            ->andWhere('q.year = :year')->setParameter('year', $year)
            ->orderBy('u.name', SortDirection::Ascending)
            ->addOrderBy('t.name', SortDirection::Ascending);
        if ($userId !== null) {
            $qb->andWhere('q.user = :u')->setParameter('u', $this->context->ensureAccess($this->userRepo->find($userId)));
        }

        return ['year' => $year, 'quotas' => array_map($this->quota(...), $qb->getQuery()->getResult())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_set_absence_quota',
        title: 'Set an individual absence quota (admin)',
        description: 'Sets a user\'s quota of an absence type for a year, overriding the type default (e.g. "Anna gets 28 vacation days in 2027"). '
            . 'Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function setQuota(
        int $userId,
        #[Schema(description: 'Absence type by name, key or id (see admin_list_absence_types)')]
        string $type,
        #[Schema(description: 'Days, at most 366 (0.5 steps while half days are enabled)', minimum: 0, maximum: 366)]
        float $quotaDays,
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
        #[Schema(description: 'Whether requests may exceed this quota; omitted: unchanged (a new quota: as the absence type says)')]
        ?bool $allowOverLimit = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $user        = $this->context->ensureAccess($this->userRepo->find($userId));
        $absenceType = $this->findType($type);
        $year      ??= (int) $this->context->now()->format('Y');

        $input                 = new QuotaInput();
        $input->quotaDays      = $quotaDays;
        $input->allowOverLimit = $allowOverLimit ?? $this->quotaRepo->findOneFor($user, $absenceType, $year)?->isAllowOverLimit();

        return ['quota' => $this->quota($this->context->run(fn() => $this->service->setQuota($user, $absenceType, $year, $input)))];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_remove_absence_quota',
        title: 'Remove an individual absence quota (admin)',
        description: 'Removes a user\'s individual quota of a type for a year, so the type default applies again. removed = false if there was none.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function removeQuota(
        int $userId,
        #[Schema(description: 'Absence type by name, key or id (see admin_list_absence_types)')]
        string $type,
        #[Schema(description: 'Year; default current year', minimum: 1970, maximum: 2999)]
        ?int $year = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $user        = $this->context->ensureAccess($this->userRepo->find($userId));
        $absenceType = $this->findType($type);
        $year      ??= (int) $this->context->now()->format('Y');

        return [
            'userId'  => $user->getId(),
            'type'    => $absenceType->getName(),
            'year'    => $year,
            'removed' => $this->service->removeQuota($user, $absenceType, $year),
            'default' => $absenceType->getDefaultYearlyQuotaDays(),
        ];
    }

    /**
     * Also inactive types: admins manage them.
     */
    private function findType(string $value): AbsenceType
    {
        return $this->context->pick($this->allTypes(), $value, 'mcp.error.unknown_absence_type');
    }

    /**
     * @return list<AbsenceType>
     */
    private function allTypes(): array
    {
        return $this->typeRepo->findBy([], ['name' => 'ASC', 'id' => 'ASC']);
    }

    /**
     * @return array<string,mixed>
     */
    private function type(AbsenceType $type): array
    {
        return [
            'id'                     => $type->getId(),
            'key'                    => $type->getKeyName(),
            'name'                   => $type->getName(),
            'active'                 => $type->isActive(),
            'requiresApproval'       => $type->requiresApproval(),
            'requiresQuota'          => $type->requiresQuota(),
            'defaultYearlyQuotaDays' => $type->getDefaultYearlyQuotaDays(),
            'allowOverLimit'         => $type->isAllowOverLimit(),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function quota(AbsenceQuota $quota): array
    {
        return [
            'userId'         => $quota->getUser()->getId(),
            'userName'       => $quota->getUser()->getName(),
            'type'           => $quota->getType()->getName(),
            'year'           => $quota->getYear(),
            // null = the type default applies (quotas created in the admin UI may leave it empty)
            'quotaDays'      => $quota->getQuotaDays(),
            // null = as the absence type says
            'allowOverLimit' => $quota->isAllowOverLimit(),
        ];
    }
}
