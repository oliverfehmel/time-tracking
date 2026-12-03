<?php

namespace App\Service;

/**
 * The path an admin uses to change the settings from outside the web UI; it cannot be switched off through itself.
 */
enum AccessChannel: string
{
    case Api = 'api';
    case Mcp = 'mcp';
}
