<?php

namespace App\Mcp\Tool;

use App\Api\Dto\UserInput;
use App\Entity\User;
use App\Mcp\McpContext;
use App\Repository\UserRepository;
use App\Service\UserAdminService;
use App\Service\UserTimeZone;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Schema\ToolAnnotations;
use SortDirection;

/**
 * User administration (admins only): the same rules as the admin UI and the REST API.
 */
final readonly class AdminUserTools
{
    /** Time zone parameter value that switches a user back to the organisation default */
    private const string DEFAULT_ZONE = 'default';

    /** Balance start parameter value that removes the date */
    private const string NO_DATE = 'none';

    public function __construct(
        private McpContext $context,
        private UserRepository $userRepo,
        private UserAdminService $service,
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

        return ['users' => array_map($this->user(...), $users)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_create_user',
        title: 'Create a user (admin)',
        description: 'Creates a user who can sign in with the email address and password. Confirm the details with the user first, '
            . 'and tell them to pass the password on securely.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
    )]
    public function create(
        string $email,
        #[Schema(description: 'Display name')]
        string $name,
        #[Schema(description: 'Initial password, at least 8 characters', minLength: 8)]
        string $password,
        #[Schema(description: 'Daily target working time in minutes, e.g. 480 for 8 hours (0 = no target time)', minimum: 0, maximum: 1440)]
        int $dailyWorkMinutes,
        #[Schema(description: 'Grant administrator rights')]
        bool $admin = false,
        #[Schema(description: 'Personal time zone (IANA, e.g. "Europe/Berlin"); default: the organisation default')]
        ?string $timeZone = null,
        #[Schema(description: 'First day with target time and of the overtime balance (YYYY-MM-DD), e.g. the first working day; default: none')]
        ?string $balanceStartDate = null,
        #[Schema(description: 'Overtime balance in minutes at the balance start, negative for a deficit (e.g. -150); only used with carry-over', minimum: -User::MAX_OPENING_BALANCE_MINUTES, maximum: User::MAX_OPENING_BALANCE_MINUTES)]
        int $openingBalanceMinutes = 0,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $input = new UserInput();
        McpContext::overlay($input, [
            'email'                 => trim($email),
            'name'                  => $name,
            'password'              => $password,
            'dailyWorkMinutes'      => $dailyWorkMinutes,
            'admin'                 => $admin,
            'timeZone'              => $this->zone($timeZone),
            'balanceStartDate'      => $this->date($balanceStartDate),
            'openingBalanceMinutes' => $openingBalanceMinutes,
        ]);
        $this->context->validate($input);

        return ['user' => $this->user($this->context->run(fn() => $this->service->create($input)))];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_update_user',
        title: 'Update a user (admin)',
        description: 'Changes the given fields of a user (ids from admin_list_users); omitted fields stay as they are. '
            . 'Admins cannot remove their own admin rights. Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function update(
        int $userId,
        ?string $email = null,
        #[Schema(description: 'Display name')]
        ?string $name = null,
        #[Schema(description: 'New password, at least 8 characters', minLength: 8)]
        ?string $password = null,
        #[Schema(description: 'Daily target working time in minutes, e.g. 480 for 8 hours', minimum: 0, maximum: 1440)]
        ?int $dailyWorkMinutes = null,
        #[Schema(description: 'Grant (true) or remove (false) administrator rights')]
        ?bool $admin = null,
        #[Schema(description: 'Personal time zone (IANA, e.g. "Europe/Berlin"), or "default" for the organisation default')]
        ?string $timeZone = null,
        #[Schema(description: 'First day with target time and of the overtime balance (YYYY-MM-DD), or "none" to remove it')]
        ?string $balanceStartDate = null,
        #[Schema(description: 'Overtime balance in minutes at the balance start, negative for a deficit; only used with carry-over', minimum: -User::MAX_OPENING_BALANCE_MINUTES, maximum: User::MAX_OPENING_BALANCE_MINUTES)]
        ?int $openingBalanceMinutes = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $user = $this->context->ensureAccess($this->userRepo->find($userId));

        $input = UserInput::fromUser($user);
        $given = McpContext::overlay($input, [
            'email'                 => $email === null ? null : trim($email),
            'name'                  => $name,
            'password'              => $password,
            'dailyWorkMinutes'      => $dailyWorkMinutes,
            'admin'                 => $admin,
            'openingBalanceMinutes' => $openingBalanceMinutes,
        ]);
        // These two may be cleared, so a null from the zone()/date() mapping is set as well
        if ($timeZone !== null) {
            $input->timeZone = $this->zone($timeZone);
            $given[]         = 'timeZone';
        }
        if ($balanceStartDate !== null) {
            $input->balanceStartDate = $this->date($balanceStartDate);
            $given[]                 = 'balanceStartDate';
        }
        $this->context->validate($input, $given);

        $this->context->run(fn() => $this->service->update($user, $input, $this->context->user()));

        return ['user' => $this->user($user)];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_delete_user',
        title: 'Delete a user (admin)',
        description: 'Deletes a user without recorded data (time entries, absences, quotas, work locations, decided requests). '
            . 'Admins cannot delete themselves. This cannot be undone: confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
    )]
    public function delete(int $userId): array
    {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();
        $user = $this->context->ensureAccess($this->userRepo->find($userId));
        $data = $this->user($user);

        $this->context->run(fn() => $this->service->delete($user, $this->context->user()));

        return ['deleted' => $data];
    }

    /**
     * @return array<string,mixed>
     */
    private function user(User $user): array
    {
        return [
            'id'               => $user->getId(),
            'name'             => $user->getName(),
            'email'            => $user->getEmail(),
            'admin'            => in_array('ROLE_ADMIN', $user->getRoles(), true),
            'dailyWorkMinutes' => $user->getDailyWorkMinutes(),
            'timeZone'         => $this->userTimeZone->zoneOf($user),
            'balanceStartDate' => $user->getBalanceStartDate()?->format('Y-m-d'),
            'openingBalance'   => $this->context->signedDuration($user->getOpeningBalanceMinutes() * 60),
        ];
    }

    /**
     * "YYYY-MM-DD" (also "today"/"yesterday") as the DTO's "Y-m-d", or null for "none"/empty.
     */
    private function date(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || strtolower($value) === self::NO_DATE ? null : $this->context->parseDate($value)->format('Y-m-d');
    }

    private function zone(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' || strtolower($value) === self::DEFAULT_ZONE ? null : $value;
    }
}
