<?php

namespace App\Api\View;

use App\Api\ApiDates;
use App\Entity\User;
use OpenApi\Attributes as OA;

#[OA\Schema(description: 'A user account')]
final readonly class UserView
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
        #[OA\Property(description: 'Has administrator rights')]
        public bool $admin,
        #[OA\Property(description: 'Stored roles plus ROLE_USER (the role hierarchy, e.g. ROLE_ALLOWED_TO_SWITCH, is not expanded)')]
        public array $roles,
        #[OA\Property(description: 'Daily target working time in minutes')]
        public int $dailyWorkMinutes,
        #[OA\Property(description: 'Personal time zone (IANA identifier), null = the organisation default; /me reports the zone in effect', example: 'America/New_York')]
        public ?string $timeZone,
        #[OA\Property(description: 'First day with target time (none before it, also in earlier years) and of the overtime balance, e.g. the first working day; without carry-over the balance of its year starts there with 0. null = no target-time limit; the balance starts on 1 January, with carry-over on the day of the first time entry, at the latest today', format: 'date', example: '2026-04-01')]
        public ?string $balanceStartDate,
        #[OA\Property(description: 'Overtime balance in minutes at the start of the balance (negative = deficit), only used with carry-over')]
        public int $openingBalanceMinutes,
    ) {}

    public static function from(User $user): self
    {
        $roles = array_values($user->getRoles());

        return new self(
            id: (int) $user->getId(),
            email: (string) $user->getEmail(),
            name: $user->getName(),
            admin: in_array('ROLE_ADMIN', $roles, true),
            roles: $roles,
            dailyWorkMinutes: $user->getDailyWorkMinutes(),
            timeZone: $user->getTimeZone(),
            balanceStartDate: ApiDates::date($user->getBalanceStartDate()),
            openingBalanceMinutes: $user->getOpeningBalanceMinutes(),
        );
    }
}
