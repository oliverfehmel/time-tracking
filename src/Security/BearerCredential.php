<?php

namespace App\Security;

/**
 * The credential a stateless request was authenticated with — a personal API token or an OAuth access token. The
 * token handlers store it as request attribute {@see self::REQUEST_ATTRIBUTE}, so later code can check its scope.
 */
interface BearerCredential
{
    public const string REQUEST_ATTRIBUTE = '_api_token';

    /**
     * Whether the credential may change data (scope read_write), not only read it.
     */
    public function allowsWrite(): bool;
}
