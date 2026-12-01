<?php

namespace App\Service;

use App\Entity\ExternalAccess;
use App\Entity\User;
use App\Repository\SettingsRepository;

/**
 * Decides who may use the access paths outside the web UI, as configured in the general settings: the REST API
 * (personal API tokens) and the MCP server (OAuth connections and API tokens).
 */
final readonly class ExternalAccessPolicy
{
    public function __construct(private SettingsRepository $settingsRepo) {}

    public function allowsApi(User $user): bool
    {
        return $this->settingsRepo->getOrCreate()->getApiAccess()->allows(self::isAdmin($user));
    }

    public function allowsMcp(User $user): bool
    {
        return $this->settingsRepo->getOrCreate()->getMcpAccess()->allows(self::isAdmin($user));
    }

    /**
     * Whether the MCP server is offered at all (for anybody) — otherwise its discovery and registration endpoints
     * are hidden.
     */
    public function isMcpEnabled(): bool
    {
        return $this->settingsRepo->getOrCreate()->getMcpAccess() !== ExternalAccess::Disabled;
    }

    private static function isAdmin(User $user): bool
    {
        return in_array('ROLE_ADMIN', $user->getRoles(), true);
    }
}
