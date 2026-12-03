<?php

namespace App\Mcp\Tool;

use App\Api\Dto\HolidayInput;
use App\Entity\Holiday;
use App\Entity\User;
use App\Mcp\McpContext;
use App\Repository\HolidayRepository;
use App\Repository\UserRepository;
use App\Service\HolidayAdminService;
use Doctrine\DBAL\Types\Types;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * Holidays and their assignment to users (admins only): the same rules as the admin UI and the REST API.
 */
final readonly class AdminHolidayTools
{
    public function __construct(
        private McpContext $context,
        private HolidayRepository $holidayRepo,
        private UserRepository $userRepo,
        private HolidayAdminService $service,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_list_holidays',
        title: 'List all holidays (admin)',
        description: 'All holidays of a period with the users they are assigned to (a holiday only reduces the target time of its users; halfDay = only half the day is off).',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function list(
        #[Schema(description: 'First day, "YYYY-MM-DD"; default January 1st of the current year')]
        ?string $from = null,
        #[Schema(description: 'Last day (inclusive), "YYYY-MM-DD"; default December 31st of the year of from')]
        ?string $to = null,
        #[Schema(description: 'Only holidays assigned to this user id')]
        ?int $userId = null,
    ): array {
        $this->context->assertAdmin();
        $fromDay = $from === null || trim($from) === '' ? $this->context->today()->modify('first day of january this year') : $this->context->parseDate($from);
        $toDay   = $to === null || trim($to) === '' ? $fromDay->modify('last day of december this year') : $this->context->parseDate($to);

        $qb = $this->holidayRepo->createQueryBuilder('h')
            ->leftJoin('h.users', 'assigned')->addSelect('assigned')
            ->andWhere('h.date >= :from')->setParameter('from', $fromDay, Types::DATE_IMMUTABLE)
            ->andWhere('h.date <= :to')->setParameter('to', $toDay, Types::DATE_IMMUTABLE)
            ->orderBy('h.date', SortDirection::Ascending)
            ->addOrderBy('h.id', SortDirection::Ascending);
        if ($userId !== null) {
            $qb->andWhere(':u MEMBER OF h.users')->setParameter('u', $this->context->ensureAccess($this->userRepo->find($userId)));
        }

        return ['holidays' => array_map($this->holiday(...), $qb->getQuery()->getResult())];
    }

    /**
     * @param list<int>|null $userIds
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_create_holiday',
        title: 'Create a holiday (admin)',
        description: 'Creates a holiday (a non-working day that reduces the target time) for the given users or all users, e.g. a regional public holiday. '
            . 'Half-day holidays only while half days are enabled. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: false, idempotentHint: false),
    )]
    public function create(
        string $name,
        #[Schema(description: 'Day, "YYYY-MM-DD"')]
        string $date,
        #[Schema(description: 'Only half the day is off (e.g. December 24th)')]
        bool $halfDay = false,
        #[Schema(description: 'Ids of the users it applies to (see admin_list_users)', items: ['type' => 'integer'])]
        ?array $userIds = null,
        #[Schema(description: 'Assign it to all current users instead of userIds')]
        bool $allUsers = false,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $input = new HolidayInput();
        McpContext::overlay($input, [
            'name'    => $name,
            'date'    => $this->context->parseDate($date)->format('Y-m-d'),
            'halfDay' => $halfDay,
            'userIds' => $this->userIds($userIds, $allUsers),
        ]);
        $this->context->validate($input);

        $holiday = new Holiday();
        $this->context->run(fn() => $this->service->save($holiday, $input));

        return ['holiday' => $this->holiday($holiday)];
    }

    /**
     * @param list<int>|null $userIds
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_update_holiday',
        title: 'Update a holiday (admin)',
        description: 'Changes the given fields of a holiday (ids from admin_list_holidays); omitted fields stay as they are. '
            . 'userIds or allUsers replace the assignment. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function update(
        int $id,
        ?string $name = null,
        #[Schema(description: 'Day, "YYYY-MM-DD"')]
        ?string $date = null,
        #[Schema(description: 'Only half the day is off; switching it on needs half days to be enabled')]
        ?bool $halfDay = null,
        #[Schema(description: 'Ids of the users it applies to (replaces the assignment; [] = nobody)', items: ['type' => 'integer'])]
        ?array $userIds = null,
        #[Schema(description: 'Assign it to all current users (replaces the assignment)')]
        bool $allUsers = false,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $holiday = $this->context->ensureAccess($this->holidayRepo->find($id));

        $input = HolidayInput::fromHoliday($holiday);
        $given = McpContext::overlay($input, [
            'name'    => $name,
            'date'    => $date === null ? null : $this->context->parseDate($date)->format('Y-m-d'),
            'halfDay' => $halfDay,
            'userIds' => $userIds === null && !$allUsers ? null : $this->userIds($userIds, $allUsers),
        ]);
        $this->context->validate($input, $given);

        $this->context->run(fn() => $this->service->save($holiday, $input));

        return ['holiday' => $this->holiday($holiday)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_delete_holiday',
        title: 'Delete a holiday (admin)',
        description: 'Deletes a holiday for all its users; their target time on that day counts again. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
    )]
    public function delete(int $id): array
    {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $holiday = $this->context->ensureAccess($this->holidayRepo->find($id));
        $data    = $this->holiday($holiday);

        $this->service->delete($holiday);

        return ['deleted' => $data];
    }

    /**
     * @param list<int>|null $userIds
     * @return list<int>
     */
    private function userIds(?array $userIds, bool $allUsers): array
    {
        if ($allUsers && $userIds !== null) {
            throw new ToolCallException($this->context->trans('mcp.error.users_or_all_users'));
        }
        if (!$allUsers) {
            return array_values(array_map('intval', $userIds ?? []));
        }

        return array_map(static fn(User $u) => (int) $u->getId(), $this->userRepo->findAll());
    }

    /**
     * @return array<string,mixed>
     */
    private function holiday(Holiday $holiday): array
    {
        return [
            'id'      => $holiday->getId(),
            'date'    => $holiday->getDate()->format('Y-m-d'),
            'name'    => $holiday->getName(),
            'halfDay' => $holiday->isHalfDay(),
            'users'   => array_values(array_map(static fn(User $u) => ['id' => $u->getId(), 'name' => $u->getName()], $holiday->getUsers()->toArray())),
        ];
    }
}
