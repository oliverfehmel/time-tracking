<?php

namespace App\Api\Dto;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /settings (merge patch). The logo is replaced with PUT /settings/logo.
 *
 * Built from the stored settings (fromSettings()). The initial values are those of a new installation; without them
 * Nelmio would document every field as required, although a merge patch sends only the ones to change.
 */
#[OA\Schema(description: 'Merge patch: send only the settings to change, omitted ones keep their current value. The defaults are those of a new installation.')]
final class SettingsInput
{
    #[Assert\Range(min: 0, max: SettingsType::MAX_PAUSE_MINUTES)]
    #[OA\Property(description: 'Minutes deducted as break from a day with more than 6 hours of work')]
    public int $autoPauseAfterSixHours = 0;

    #[Assert\Range(min: 0, max: SettingsType::MAX_PAUSE_MINUTES)]
    #[OA\Property(description: 'Minutes deducted as break from a day with more than 9 hours of work (instead of the 6-hour break)')]
    public int $autoPauseAfterNineHours = 0;

    #[OA\Property(description: 'Regular users may change time entries and work locations of the current and previous month')]
    public bool $usersAreAllowedToChangeTimeEntries = true;

    #[OA\Property(description: 'Half-day holidays, absence requests and quotas can be entered')]
    public bool $halfDaysEnabled = false;

    #[OA\Property(description: "Carry each user's overtime balance over into the next year, from their balance start; off = every year starts at 0")]
    public bool $overtimeCarryOver = false;

    #[OA\Property(description: "Which year's quota an absence spanning New Year is charged to: each year with its own days (per_day), the year it starts (start_year) or the year it ends (end_year)")]
    public CrossYearQuota $crossYearQuota = CrossYearQuota::PerDay;

    #[OA\Property(description: 'Who may use the REST API. It cannot be disabled through the API itself (that would lock out the caller).')]
    public ExternalAccess $apiAccess = ExternalAccess::Everyone;

    #[OA\Property(description: 'Who may use the MCP server for AI assistants')]
    public ExternalAccess $mcpAccess = ExternalAccess::Disabled;

    public static function fromSettings(Settings $settings): self
    {
        $input                                     = new self();
        $input->autoPauseAfterSixHours             = $settings->getAutoPauseAfterSixHours();
        $input->autoPauseAfterNineHours            = $settings->getAutoPauseAfterNineHours();
        $input->usersAreAllowedToChangeTimeEntries = $settings->isUsersAreAllowedToChangeTimeEntries();
        $input->halfDaysEnabled                    = $settings->isHalfDaysEnabled();
        $input->overtimeCarryOver                  = $settings->isOvertimeCarryOver();
        $input->crossYearQuota                     = $settings->getCrossYearQuota();
        $input->apiAccess                          = $settings->getApiAccess();
        $input->mcpAccess                          = $settings->getMcpAccess();

        return $input;
    }
}
