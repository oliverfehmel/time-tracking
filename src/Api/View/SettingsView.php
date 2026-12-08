<?php

namespace App\Api\View;

use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use OpenApi\Attributes as OA;

final readonly class SettingsView
{
    public function __construct(
        #[OA\Property(description: 'Minutes deducted as break from a day with more than 6 hours of work')]
        public int $autoPauseAfterSixHours,
        #[OA\Property(description: 'Minutes deducted as break from a day with more than 9 hours of work')]
        public int $autoPauseAfterNineHours,
        #[OA\Property(description: 'Regular users may change time entries and work locations of the current and previous month')]
        public bool $usersAreAllowedToChangeTimeEntries,
        #[OA\Property(description: 'Half-day holidays, absence requests and quotas can be entered')]
        public bool $halfDaysEnabled,
        #[OA\Property(description: "Each user's overtime balance is carried over into the next year, from their balance start")]
        public bool $overtimeCarryOver,
        #[OA\Property(description: "Which year's quota an absence spanning New Year is charged to: each year with its own days (per_day), the year it starts (start_year) or the year it ends (end_year)")]
        public CrossYearQuota $crossYearQuota,
        #[OA\Property(description: 'Who may use the REST API')]
        public ExternalAccess $apiAccess,
        #[OA\Property(description: 'Who may use the MCP server for AI assistants')]
        public ExternalAccess $mcpAccess,
        #[OA\Property(description: 'Absolute URL of the logo; null = none (the app name is shown)', format: 'uri')]
        public ?string $logoUrl,
    ) {}

    public static function from(Settings $settings, ?string $logoUrl): self
    {
        return new self(
            autoPauseAfterSixHours: $settings->getAutoPauseAfterSixHours(),
            autoPauseAfterNineHours: $settings->getAutoPauseAfterNineHours(),
            usersAreAllowedToChangeTimeEntries: $settings->isUsersAreAllowedToChangeTimeEntries(),
            halfDaysEnabled: $settings->isHalfDaysEnabled(),
            overtimeCarryOver: $settings->isOvertimeCarryOver(),
            crossYearQuota: $settings->getCrossYearQuota(),
            apiAccess: $settings->getApiAccess(),
            mcpAccess: $settings->getMcpAccess(),
            logoUrl: $logoUrl,
        );
    }
}
