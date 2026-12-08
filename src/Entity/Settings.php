<?php

namespace App\Entity;

use App\Repository\SettingsRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: SettingsRepository::class)]
class Settings
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(type: 'integer')]
    private int $autoPauseAfterSixHours = 0;

    #[ORM\Column(type: 'integer')]
    private int $autoPauseAfterNineHours = 0;

    #[ORM\Column(type: 'boolean')]
    private bool $usersAreAllowedToChangeTimeEntries = true;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $halfDaysEnabled = false;

    /** Carry each user's overtime balance over into the next year, starting on their balance start (see User) */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $overtimeCarryOver = false;

    /** Which year's quota an absence spanning New Year is charged to */
    #[ORM\Column(length: 10, enumType: CrossYearQuota::class, options: ['default' => 'per_day'])]
    private CrossYearQuota $crossYearQuota = CrossYearQuota::PerDay;

    /** Who may use the REST API (/api/v1) with personal API tokens */
    #[ORM\Column(length: 10, enumType: ExternalAccess::class, options: ['default' => 'all'])]
    private ExternalAccess $apiAccess = ExternalAccess::Everyone;

    /** Who may connect AI assistants through the MCP server (/mcp) */
    #[ORM\Column(length: 10, enumType: ExternalAccess::class, options: ['default' => 'disabled'])]
    private ExternalAccess $mcpAccess = ExternalAccess::Disabled;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $logoFilename = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $faviconVersion = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getAutoPauseAfterSixHours(): int
    {
        return $this->autoPauseAfterSixHours;
    }

    public function setAutoPauseAfterSixHours(int $autoPauseAfterSixHours): void
    {
        $this->autoPauseAfterSixHours = $autoPauseAfterSixHours;
    }

    public function getAutoPauseAfterNineHours(): int
    {
        return $this->autoPauseAfterNineHours;
    }

    public function setAutoPauseAfterNineHours(int $autoPauseAfterNineHours): void
    {
        $this->autoPauseAfterNineHours = $autoPauseAfterNineHours;
    }

    public function isUsersAreAllowedToChangeTimeEntries(): bool
    {
        return $this->usersAreAllowedToChangeTimeEntries;
    }

    public function setUsersAreAllowedToChangeTimeEntries(bool $usersAreAllowedToChangeTimeEntries): void
    {
        $this->usersAreAllowedToChangeTimeEntries = $usersAreAllowedToChangeTimeEntries;
    }

    public function isHalfDaysEnabled(): bool
    {
        return $this->halfDaysEnabled;
    }

    public function setHalfDaysEnabled(bool $halfDaysEnabled): void
    {
        $this->halfDaysEnabled = $halfDaysEnabled;
    }

    public function isOvertimeCarryOver(): bool
    {
        return $this->overtimeCarryOver;
    }

    public function setOvertimeCarryOver(bool $overtimeCarryOver): void
    {
        $this->overtimeCarryOver = $overtimeCarryOver;
    }

    public function getCrossYearQuota(): CrossYearQuota
    {
        return $this->crossYearQuota;
    }

    public function setCrossYearQuota(CrossYearQuota $crossYearQuota): void
    {
        $this->crossYearQuota = $crossYearQuota;
    }

    public function getApiAccess(): ExternalAccess
    {
        return $this->apiAccess;
    }

    public function setApiAccess(ExternalAccess $apiAccess): void
    {
        $this->apiAccess = $apiAccess;
    }

    public function getMcpAccess(): ExternalAccess
    {
        return $this->mcpAccess;
    }

    public function setMcpAccess(ExternalAccess $mcpAccess): void
    {
        $this->mcpAccess = $mcpAccess;
    }

    public function getLogoFilename(): ?string
    {
        return $this->logoFilename;
    }

    public function setLogoFilename(?string $logoFilename): void
    {
        $this->logoFilename = $logoFilename;
    }

    public function getFaviconVersion(): ?string
    {
        return $this->faviconVersion;
    }

    public function setFaviconVersion(?string $faviconVersion): void
    {
        $this->faviconVersion = $faviconVersion;
    }
}
