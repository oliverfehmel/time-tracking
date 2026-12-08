<?php

namespace App\Mcp\Tool;

use App\Api\Dto\SettingsInput;
use App\Entity\CrossYearQuota;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Form\SettingsType;
use App\Mcp\McpContext;
use App\Service\AccessChannel;
use App\Service\SettingsAdminService;
use Mcp\Capability\Attribute\McpTool;
use Mcp\Capability\Attribute\Schema;
use Mcp\Exception\ToolCallException;
use Mcp\Schema\ToolAnnotations;

/**
 * The general settings and the logo (admins only): the same rules as the settings page and the REST API.
 */
final readonly class AdminSettingsTools
{
    private const array ACCESS = ['disabled', 'admins', 'all'];

    private const array CROSS_YEAR_QUOTA = ['per_day', 'start_year', 'end_year'];

    public function __construct(
        private McpContext $context,
        private SettingsAdminService $service,
    ) {}

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_get_settings',
        title: 'Settings (admin)',
        description: 'The general settings: automatic breaks, whether regular users may change past times, half days, whether the '
            . 'overtime balance is carried over into the next year, which year\'s quota an absence spanning New Year is charged to, who may use the REST API and this MCP server (disabled, admins, all), '
            . 'and the logo.',
        annotations: new ToolAnnotations(readOnlyHint: true),
    )]
    public function get(): array
    {
        $this->context->assertAdmin();

        return ['settings' => $this->settings($this->service->settings())];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_update_settings',
        title: 'Update settings (admin)',
        description: 'Changes the given settings; omitted ones stay as they are. The MCP server cannot be disabled from here (that would '
            . 'end this connection) — use the settings page. These settings apply to everybody: confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: true),
    )]
    public function update(
        #[Schema(description: 'Minutes deducted as break from a day with more than 6 hours of work', minimum: 0, maximum: SettingsType::MAX_PAUSE_MINUTES)]
        ?int $autoPauseAfterSixHours = null,
        #[Schema(description: 'Minutes deducted as break from a day with more than 9 hours of work (instead of the 6-hour break)', minimum: 0, maximum: SettingsType::MAX_PAUSE_MINUTES)]
        ?int $autoPauseAfterNineHours = null,
        #[Schema(description: 'Regular users may change time entries and work locations of the current and previous month')]
        ?bool $usersAreAllowedToChangeTimeEntries = null,
        #[Schema(description: 'Half-day holidays, absence requests and quotas can be entered')]
        ?bool $halfDaysEnabled = null,
        #[Schema(description: "Carry each user's overtime balance over into the next year, from their balance start (off: every year starts at 0)")]
        ?bool $overtimeCarryOver = null,
        #[Schema(description: "Which year's quota an absence spanning New Year is charged to: each year with its own days (per_day), the year it starts (start_year) or the year it ends (end_year)", enum: [...self::CROSS_YEAR_QUOTA, null])]
        ?string $crossYearQuota = null,
        #[Schema(description: 'Who may use the REST API', enum: [...self::ACCESS, null])]
        ?string $apiAccess = null,
        #[Schema(description: 'Who may use this MCP server; "disabled" is refused here', enum: [...self::ACCESS, null])]
        ?string $mcpAccess = null,
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $input = SettingsInput::fromSettings($this->service->settings());
        $given = McpContext::overlay($input, [
            'autoPauseAfterSixHours'             => $autoPauseAfterSixHours,
            'autoPauseAfterNineHours'            => $autoPauseAfterNineHours,
            'usersAreAllowedToChangeTimeEntries' => $usersAreAllowedToChangeTimeEntries,
            'halfDaysEnabled'                    => $halfDaysEnabled,
            'overtimeCarryOver'                  => $overtimeCarryOver,
            'crossYearQuota'                     => $this->crossYearQuota($crossYearQuota),
            'apiAccess'                          => $this->access($apiAccess),
            'mcpAccess'                          => $this->access($mcpAccess),
        ]);
        $this->context->validate($input, $given);

        return ['settings' => $this->settings($this->context->run(fn() => $this->service->update($input, AccessChannel::Mcp)))];
    }

    /**
     * @return array<string,mixed>
     */
    #[McpTool(
        name: 'admin_upload_logo',
        title: 'Upload a logo (admin)',
        description: 'Replaces the logo shown in the app and generates the favicons from it. PNG, JPEG, WebP or SVG, sent base64-encoded; '
            . 'at most about 3 MB here (a request may carry 4 MB of base64 text; larger logos up to 4 MB via the settings page). SVGs are cleaned '
            . 'of scripts and external references. Errors about the file refer to it as "logo". Confirm with the user first.',
        annotations: new ToolAnnotations(readOnlyHint: false, destructiveHint: true, idempotentHint: false),
    )]
    public function uploadLogo(
        #[Schema(description: 'The image file, base64-encoded (a "data:image/...;base64," prefix is allowed)')]
        string $content,
        #[Schema(description: 'File name, e.g. "logo.svg"; only used to name the stored file')]
        string $filename = 'logo',
    ): array {
        $this->context->assertAdmin();
        $this->context->assertCanWrite();

        $base64 = preg_replace('/^data:[^,]*;base64,/i', '', trim($content));
        $bytes  = base64_decode(preg_replace('/\s+/', '', (string) $base64), true);
        if ($bytes === false || $bytes === '') {
            throw new ToolCallException($this->context->trans('mcp.error.invalid_base64'));
        }

        return ['settings' => $this->settings($this->context->run(fn() => $this->service->replaceLogo($bytes, basename(trim($filename)))))];
    }

    private function access(?string $value): ?ExternalAccess
    {
        if ($value === null) {
            return null;
        }

        // The input schema allows only these values; the check holds when a call gets past it
        return ExternalAccess::tryFrom($value)
            ?? throw new ToolCallException($this->context->trans('mcp.error.invalid_access', ['%value%' => $value, '%choices%' => implode(', ', self::ACCESS)]));
    }

    private function crossYearQuota(?string $value): ?CrossYearQuota
    {
        if ($value === null) {
            return null;
        }

        // The input schema allows only these values; the check holds when a call gets past it
        return CrossYearQuota::tryFrom($value)
            ?? throw new ToolCallException($this->context->trans('mcp.error.invalid_cross_year_quota', ['%value%' => $value, '%choices%' => implode(', ', self::CROSS_YEAR_QUOTA)]));
    }

    /**
     * @return array<string,mixed>
     */
    private function settings(Settings $settings): array
    {
        return [
            'autoPauseAfterSixHours'             => $settings->getAutoPauseAfterSixHours(),
            'autoPauseAfterNineHours'            => $settings->getAutoPauseAfterNineHours(),
            'usersAreAllowedToChangeTimeEntries' => $settings->isUsersAreAllowedToChangeTimeEntries(),
            'halfDaysEnabled'                    => $settings->isHalfDaysEnabled(),
            'overtimeCarryOver'                  => $settings->isOvertimeCarryOver(),
            'crossYearQuota'                     => $settings->getCrossYearQuota()->value,
            'apiAccess'                          => $settings->getApiAccess()->value,
            'mcpAccess'                          => $settings->getMcpAccess()->value,
            'logoUrl'                            => $this->service->logoUrl($settings),
        ];
    }
}
