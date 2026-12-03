<?php

namespace App\Service;

use App\Entity\Settings;
use App\Entity\User;

/**
 * The running overtime balances of the admin user list: each one over the user's own local days, up to their today
 * (the same number their dashboard and the current year's report show).
 */
final readonly class AdminBalanceOverview
{
    public function __construct(
        private OvertimeBalanceCalculator $balanceCalc,
        private UserTimeZone $userTimeZone,
    ) {}

    /**
     * User id => balance in seconds, null when the user's balance only starts after this year. Switches to each
     * user's zone and back to the current one afterwards.
     *
     * @param list<User> $users
     * @return array<int, ?int>
     */
    public function currentBalances(array $users, Settings $settings): array
    {
        $balances = [];
        foreach ($users as $user) {
            $balances[$user->getId()] = $this->userTimeZone->runAs($user, fn (): ?int => $this->balanceCalc->currentBalance($user, $settings));
        }

        return $balances;
    }
}
