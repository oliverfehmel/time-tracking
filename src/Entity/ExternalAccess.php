<?php

namespace App\Entity;

/**
 * Who may use an access path outside the web UI (REST API, MCP) — configured in the general settings.
 */
enum ExternalAccess: string
{
    case Disabled = 'disabled';
    case Admins   = 'admins';
    case Everyone = 'all';

    public function allows(bool $isAdmin): bool
    {
        return match ($this) {
            self::Disabled => false,
            self::Admins   => $isAdmin,
            self::Everyone => true,
        };
    }

    public function label(): string
    {
        return 'settings.external_access.' . $this->value;
    }
}
