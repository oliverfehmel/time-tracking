<?php

namespace App\Security\OAuth;

/**
 * Which redirect URIs a client may register, and how a requested redirect URI is matched against the registered ones.
 *
 * Allowed: https URLs (web clients such as claude.ai), http on a loopback address (local clients such as Claude Code,
 * RFC 8252 §7.3) and private-use schemes of native apps (RFC 8252 §7.1, e.g. "cursor://…"). URLs with fragments and
 * schemes a browser would execute or that make no sense as callback are rejected.
 *
 * The consent page shows the host, so it must be the host a browser actually uses: only printable ASCII without
 * backslashes (browsers read "https://evil.com\.claude.ai" as host evil.com, and IDN homoglyphs such as a Cyrillic "с"
 * look like claude.ai), and web hosts must be plain DNS names or IP literals.
 */
final class RedirectUriPolicy
{
    private const int MAX_LENGTH       = 2000;
    private const array LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    /** DNS name of LDH labels (punycode for IDNs), IPv4 or a bracketed IPv6 literal */
    private const string WEB_HOST = '/^(?:(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?|\[[0-9a-f:.]+\])$/i';
    /** Schemes a browser executes, that make no sense as callback, or OS handlers that fetch or run what follows */
    private const array FORBIDDEN = [
        'javascript', 'data', 'file', 'vbscript', 'about', 'blob', 'filesystem', 'ftp', 'ws', 'wss', 'mailto', 'tel',
        'search', 'search-ms', 'shell', 'res', 'its', 'mk', 'mhtml', 'jar', 'view-source', 'intent', 'chrome', 'resource',
        'smb', 'nfs', 'ldap', 'telnet', 'ssh', 'sms', 'callto', 'facetime',
    ];
    /** Scheme prefixes of OS handlers (e.g. ms-excel:, ms-msdt:, ms-officecmd:) */
    private const array FORBIDDEN_PREFIXES = ['ms-'];

    public static function isAllowed(string $uri): bool
    {
        // printable ASCII only (no whitespace, no IDN homoglyphs), no fragment, no backslash
        if ($uri === '' || strlen($uri) > self::MAX_LENGTH || preg_match('/^[\x21-\x7e]+$/', $uri) !== 1
            || str_contains($uri, '#') || str_contains($uri, '\\')) {
            return false;
        }

        $parts = parse_url($uri);
        if ($parts === false || !isset($parts['scheme'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if (preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) !== 1 || in_array($scheme, self::FORBIDDEN, true)) {
            return false;
        }
        foreach (self::FORBIDDEN_PREFIXES as $prefix) {
            if (str_starts_with($scheme, $prefix)) {
                return false;
            }
        }

        return match ($scheme) {
            'https' => isset($parts['host']) && preg_match(self::WEB_HOST, (string) $parts['host']) === 1
                && !isset($parts['user']) && !isset($parts['pass']),
            'http'  => self::isLoopback($parts),
            default => true,
        };
    }

    /**
     * Returns the registered URI the requested one matches, or null. Matching is exact, except that the port of a
     * loopback redirect URI may differ (native apps pick a free port at runtime, RFC 8252 §7.3).
     *
     * @param list<string> $registered
     */
    public static function match(array $registered, string $requested): ?string
    {
        foreach ($registered as $uri) {
            if ($uri === $requested) {
                return $requested;
            }
        }

        $requestedParts = parse_url($requested);
        if ($requestedParts === false || strtolower($requestedParts['scheme'] ?? '') !== 'http' || !self::isLoopback($requestedParts)) {
            return null;
        }

        foreach ($registered as $uri) {
            $parts = parse_url($uri);
            if ($parts !== false && strtolower($parts['scheme'] ?? '') === 'http' && self::isLoopback($parts)
                && self::withoutPort($parts) === self::withoutPort($requestedParts)) {
                return $requested;
            }
        }

        return null;
    }

    /**
     * @param array<string,int|string> $parts
     */
    private static function isLoopback(array $parts): bool
    {
        return isset($parts['host']) && in_array(strtolower((string) $parts['host']), self::LOOPBACK_HOSTS, true)
            && !isset($parts['user']) && !isset($parts['pass']);
    }

    /**
     * @param array<string,int|string> $parts
     */
    private static function withoutPort(array $parts): string
    {
        return strtolower((string) $parts['host']) . ($parts['path'] ?? '') . '?' . ($parts['query'] ?? '');
    }
}
