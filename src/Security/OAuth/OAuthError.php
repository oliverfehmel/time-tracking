<?php

namespace App\Security\OAuth;

use RuntimeException;

/**
 * An OAuth protocol error (RFC 6749 §4.1.2.1 / §5.2, RFC 7591 §3.2.2). The error codes and descriptions are part of
 * the protocol and meant for client developers, so they are English and not translated.
 */
final class OAuthError extends RuntimeException
{
    public function __construct(
        public readonly string $error,
        public readonly string $description,
        public readonly int $status = 400,
    ) {
        parent::__construct($error . ': ' . $description);
    }

    public static function invalidRequest(string $description): self
    {
        return new self('invalid_request', $description);
    }

    public static function invalidClient(string $description = 'Client authentication failed.'): self
    {
        return new self('invalid_client', $description, 401);
    }

    public static function invalidGrant(string $description): self
    {
        return new self('invalid_grant', $description);
    }

    /**
     * @return array{error: string, error_description: string}
     */
    public function toArray(): array
    {
        return ['error' => $this->error, 'error_description' => $this->description];
    }
}
