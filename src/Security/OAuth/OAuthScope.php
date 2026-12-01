<?php

namespace App\Security\OAuth;

use App\Entity\ApiToken;

/**
 * OAuth scopes of the MCP server and their mapping to the scopes of personal API tokens: "read" → read-only,
 * "write" (alone or with "read") → read/write.
 */
final class OAuthScope
{
    public const string READ  = 'read';
    public const string WRITE = 'write';
    public const array ALL    = [self::READ, self::WRITE];

    /**
     * @return list<string> requested scopes; an empty or missing scope means everything
     * @throws OAuthError (invalid_scope) for unknown scopes
     */
    public static function parse(?string $scope): array
    {
        $scopes = array_values(array_unique(array_filter(explode(' ', trim((string) $scope)), static fn(string $s) => $s !== '')));
        if ($scopes === []) {
            return self::ALL;
        }

        $unknown = array_diff($scopes, self::ALL);
        if ($unknown !== []) {
            throw new OAuthError('invalid_scope', sprintf('Unknown scope "%s". Supported: %s.', implode(' ', $unknown), implode(' ', self::ALL)));
        }

        return $scopes;
    }

    /**
     * @param list<string> $scopes
     */
    public static function wantsWrite(array $scopes): bool
    {
        return in_array(self::WRITE, $scopes, true);
    }

    /**
     * The OAuth scope string for a grant scope ({@see ApiToken::SCOPE_READ} / {@see ApiToken::SCOPE_READ_WRITE}).
     */
    public static function toOAuth(string $grantScope): string
    {
        return $grantScope === ApiToken::SCOPE_READ_WRITE ? self::READ . ' ' . self::WRITE : self::READ;
    }
}
