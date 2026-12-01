<?php

namespace App\Security\OAuth;

use RuntimeException;

/**
 * An authorization request error that is reported to the client by redirecting back to its (validated) redirect URI
 * (RFC 6749 §4.1.2.1). Errors before the redirect URI is known are shown to the user instead ({@see OAuthError}).
 */
final class AuthorizationRedirectError extends RuntimeException
{
    public function __construct(
        public readonly OAuthError $error,
        public readonly string $redirectUri,
        public readonly ?string $state,
    ) {
        parent::__construct($error->getMessage(), previous: $error);
    }
}
