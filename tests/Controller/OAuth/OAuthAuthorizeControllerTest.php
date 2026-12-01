<?php

namespace App\Tests\Controller\OAuth;

use App\Controller\OAuth\OAuthAuthorizeController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OAuthAuthorizeControllerTest extends TestCase
{
    /**
     * @return iterable<string,array{string,string}>
     */
    public static function redirects(): iterable
    {
        yield 'https shows the host'            => ['https://claude.ai/api/mcp/auth_callback', 'claude.ai'];
        yield 'custom scheme keeps the scheme'  => ['evil://claude.ai/cb', 'evil://claude.ai'];
        yield 'app scheme'                      => ['cursor://anysphere.cursor-retrieval/oauth', 'cursor://anysphere.cursor-retrieval'];
        yield 'loopback shows scheme and port'  => ['http://127.0.0.1:33418/callback', 'http://127.0.0.1:33418'];
        yield 'opaque scheme'                   => ['com.example.app:/oauth', 'com.example.app:'];
    }

    #[DataProvider('redirects')]
    public function testDescribeRedirectNeverHidesTheScheme(string $uri, string $expected): void
    {
        self::assertSame($expected, OAuthAuthorizeController::describeRedirect($uri));
    }
}
