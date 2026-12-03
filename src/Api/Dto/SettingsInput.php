<?php

namespace App\Api\Dto;

use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use OpenApi\Attributes as OA;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Body of PATCH /settings (merge patch). The logo is replaced with PUT /settings/logo.
 *
 * Built only from the stored settings (fromSettings()), so the properties have no initial values: those would be
 * published as OpenAPI defaults, and generated clients could send them along and reset the other settings.
 */
final class SettingsInput
{
    #[Assert\Range(min: 0, max: SettingsType::MAX_PAUSE_MINUTES)]
    #[OA\Property(description: 'Minutes deducted as break from a day with more than 6 hours of work')]
    public int $autoPauseAfterSixHours;

    #[Assert\Range(min: 0, max: SettingsType::MAX_PAUSE_MINUTES)]
    #[OA\Property(description: 'Minutes deducted as break from a day with more than 9 hours of work (instead of the 6-hour break)')]
    public int $autoPauseAfterNineHours;

    #[OA\Property(description: 'Regular users may change time entries and work locations of the current and previous month')]
    public bool $usersAreAllowedToChangeTimeEntries;

    #[OA\Property(description: 'Half-day holidays, absence requests and quotas can be entered')]
    public bool $halfDaysEnabled;

    #[OA\Property(description: "Carry each user's overtime balance over into the next year, from their balance start; off = every year starts at 0")]
    public bool $overtimeCarryOver;

    #[OA\Property(description: 'Who may use the REST API. It cannot be disabled through the API itself (that would lock out the caller).')]
    public ExternalAccess $apiAccess;

    #[OA\Property(description: 'Who may use the MCP server for AI assistants')]
    public ExternalAccess $mcpAccess;

    public static function fromSettings(Settings $settings): self
    {
        $input                                     = new self();
        $input->autoPauseAfterSixHours             = $settings->getAutoPauseAfterSixHours();
        $input->autoPauseAfterNineHours            = $settings->getAutoPauseAfterNineHours();
        $input->usersAreAllowedToChangeTimeEntries = $settings->isUsersAreAllowedToChangeTimeEntries();
        $input->halfDaysEnabled                    = $settings->isHalfDaysEnabled();
        $input->overtimeCarryOver                  = $settings->isOvertimeCarryOver();
        $input->apiAccess                          = $settings->getApiAccess();
        $input->mcpAccess                          = $settings->getMcpAccess();

        return $input;
    }
}
