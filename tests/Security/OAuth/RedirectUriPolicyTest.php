<?php

namespace App\Tests\Security\OAuth;

use App\Security\OAuth\RedirectUriPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RedirectUriPolicyTest extends TestCase
{
    /**
     * @return iterable<string,array{string,bool}>
     */
    public static function uris(): iterable
    {
        yield 'https web client' => ['https://claude.ai/api/mcp/auth_callback', true];
        yield 'loopback localhost' => ['http://localhost:6274/oauth/callback', true];
        yield 'loopback ipv4' => ['http://127.0.0.1:33418', true];
        yield 'loopback ipv6' => ['http://[::1]:8080/cb', true];
        yield 'private-use scheme' => ['cursor://anysphere.cursor-retrieval/oauth/callback', true];
        yield 'plain http elsewhere' => ['http://example.com/cb', false];
        yield 'fragment' => ['https://claude.ai/cb#x', false];
        yield 'credentials' => ['https://user:pw@claude.ai/cb', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'office handler' => ['ms-excel:ofv|u|https://evil.example/c', false];
        yield 'windows search' => ['search-ms:query=x&crumb=location:\\\\evil.example\\share', false];
        yield 'smb share' => ['smb://evil.example/share', false];
        yield 'data' => ['data:text/html,hi', false];
        yield 'file' => ['file:///etc/passwd', false];
        yield 'no scheme' => ['/relative/cb', false];
        yield 'whitespace' => ['https://claude.ai/c b', false];
        yield 'empty' => ['', false];
        yield 'backslash host spoofing' => ['https://evil.com\\.claude.ai/cb', false];
        yield 'backslash in path' => ['https://claude.ai/a\\b', false];
        yield 'homoglyph host' => ["https://\u{0441}laude.ai/cb", false];
        yield 'non-ascii custom scheme' => ["cursor://\u{0441}ursor/cb", false];
        yield 'percent-encoded host' => ['https://evil.com%2F.claude.ai/cb', false];
        yield 'ip literal' => ['https://192.0.2.10/cb', true];
        yield 'punycode host' => ['https://xn--mnchen-3ya.de/cb', true];
    }

    #[DataProvider('uris')]
    public function testIsAllowed(string $uri, bool $allowed): void
    {
        self::assertSame($allowed, RedirectUriPolicy::isAllowed($uri));
    }

    public function testMatchIsExactExceptForLoopbackPorts(): void
    {
        $registered = ['https://claude.ai/api/mcp/auth_callback', 'http://127.0.0.1:3000/callback'];

        self::assertSame('https://claude.ai/api/mcp/auth_callback', RedirectUriPolicy::match($registered, 'https://claude.ai/api/mcp/auth_callback'));
        self::assertNull(RedirectUriPolicy::match($registered, 'https://claude.ai/api/mcp/auth_callback/'));
        self::assertNull(RedirectUriPolicy::match($registered, 'https://claude.ai:8443/api/mcp/auth_callback'));

        self::assertSame('http://127.0.0.1:51234/callback', RedirectUriPolicy::match($registered, 'http://127.0.0.1:51234/callback'));
        self::assertNull(RedirectUriPolicy::match($registered, 'http://127.0.0.1:51234/other'));
        self::assertNull(RedirectUriPolicy::match($registered, 'http://localhost:51234/callback'));
    }
}
