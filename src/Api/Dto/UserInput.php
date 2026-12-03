<?php

namespace App\Api\Dto;

use App\Api\ApiDates;
use App\Entity\User;
use App\Validator\TimeZoneIdentifier;
use App\Validator\HashablePassword;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of POST /users and PATCH /users/{id} (merge patch: send only the fields to change).
 */
final class UserInput
{
    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Email]
    #[Assert\Length(max: 180)]
    public string $email = '';

    #[Assert\NotBlank(normalizer: 'trim')]
    #[Assert\Length(max: 120)]
    public string $name = '';

    #[Assert\Range(min: 0, max: 1440)]
    #[OA\Property(description: 'Daily target working time in minutes')]
    public int $dailyWorkMinutes = 0;

    #[OA\Property(description: 'Grant administrator rights')]
    public bool $admin = false;

    #[TimeZoneIdentifier]
    #[OA\Property(description: 'Personal time zone (IANA identifier); null = the organisation default', example: 'America/New_York')]
    public ?string $timeZone = null;

    // One violation per value; the comparisons are lexical, which Assert\Date (Y-m-d) makes safe
    #[Assert\Sequentially([
        new Assert\NotBlank(allowNull: true),
        new Assert\Date(),
        new Assert\GreaterThanOrEqual(User::MIN_BALANCE_START_DATE, message: 'user.balance_start_date.range'),
        new Assert\LessThanOrEqual(User::MAX_BALANCE_START_DATE, message: 'user.balance_start_date.range'),
    ])]
    #[OA\Property(description: 'First day with target time (none before it, also in earlier years) and of the overtime balance, e.g. the first working day; without carry-over the balance of its year starts there with 0. null = no target-time limit; the balance starts on 1 January, with carry-over on the day of the first time entry, at the latest today', format: 'date', example: '2026-04-01')]
    public ?string $balanceStartDate = null;

    #[Assert\Range(min: -User::MAX_OPENING_BALANCE_MINUTES, max: User::MAX_OPENING_BALANCE_MINUTES)]
    #[OA\Property(description: 'Overtime balance in minutes at the start of the balance (negative = deficit), only used with carry-over')]
    public int $openingBalanceMinutes = 0;

    #[Assert\Length(min: 8)]
    #[HashablePassword]
    #[OA\Property(description: 'Write-only. Required on create, optional on update.', minLength: 8)]
    public ?string $password = null;

    public static function fromUser(User $user): self
    {
        $input                        = new self();
        $input->email                 = (string) $user->getEmail();
        $input->name                  = $user->getName();
        $input->dailyWorkMinutes      = $user->getDailyWorkMinutes();
        $input->admin                 = in_array('ROLE_ADMIN', $user->getRoles(), true);
        $input->timeZone              = $user->getTimeZone();
        $input->balanceStartDate      = ApiDates::date($user->getBalanceStartDate());
        $input->openingBalanceMinutes = $user->getOpeningBalanceMinutes();

        return $input;
    }
}
