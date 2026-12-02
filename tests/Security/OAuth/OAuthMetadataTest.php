<?php

namespace App\Tests\Security\OAuth;

use App\Entity\ExternalAccess;
use App\Tests\Support\FunctionalTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The discovery documents MCP clients read before they connect: protected resource metadata (RFC 9728) and
 * authorization server metadata (RFC 8414). All URLs follow the host and scheme the client connected to.
 */
final class OAuthMetadataTest extends FunctionalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        // Offered as soon as anybody may use the MCP server, so "admins only" publishes the documents, too
        $this->factory->settings(['mcpAccess' => ExternalAccess::Admins]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function protectedResourceUrls(): iterable
    {
        yield 'path-suffixed (RFC 9728 §3.1)' => ['/.well-known/oauth-protected-resource/mcp'];
        yield 'root'                         => ['/.well-known/oauth-protected-resource'];
    }

    #[DataProvider('protectedResourceUrls')]
    public function testProtectedResourceDocument(string $url): void
    {
        self::assertSame([
            'resource'                 => 'http://localhost/mcp',
            'authorization_servers'    => ['http://localhost'],
            'scopes_supported'         => ['read', 'write'],
            'bearer_methods_supported' => ['header'],
            'resource_name'            => 'Time Tracking MCP',
        ], $this->document($url));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function authorizationServerUrls(): iterable
    {
        yield 'root'          => ['/.well-known/oauth-authorization-server'];
        yield 'path-suffixed' => ['/.well-known/oauth-authorization-server/mcp'];
    }

    #[DataProvider('authorizationServerUrls')]
    public function testAuthorizationServerDocument(string $url): void
    {
        self::assertSame([
            'issuer'                                         => 'http://localhost',
            'authorization_endpoint'                         => 'http://localhost/oauth/authorize',
            'token_endpoint'                                 => 'http://localhost/oauth/token',
            'registration_endpoint'                          => 'http://localhost/oauth/register',
            'revocation_endpoint'                            => 'http://localhost/oauth/revoke',
            'scopes_supported'                               => ['read', 'write'],
            'response_types_supported'                       => ['code'],
            'response_modes_supported'                       => ['query'],
            'grant_types_supported'                          => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported'          => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported'     => ['none', 'client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported'               => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ], $this->document($url));
    }

    public function testUrlsFollowTheHostTheClientConnectedTo(): void
    {
        $server   = $this->document('https://time.example.org/.well-known/oauth-authorization-server');
        $resource = $this->document('https://time.example.org/.well-known/oauth-protected-resource/mcp');

        self::assertSame('https://time.example.org', $server['issuer']);
        self::assertSame('https://time.example.org/oauth/token', $server['token_endpoint']);
        self::assertSame('https://time.example.org/mcp', $resource['resource']);
        self::assertSame(['https://time.example.org'], $resource['authorization_servers']);
    }

    /**
     * Relies on TRUSTED_PROXIES being empty (.env): with a trusted proxy, its forwarded host is meant to be used.
     */
    public function testForwardedHeadersOfUntrustedProxiesAreIgnored(): void
    {
        $this->client->request('GET', '/.well-known/oauth-authorization-server', server: [
            'HTTP_X_FORWARDED_HOST'  => 'evil.example',
            'HTTP_X_FORWARDED_PROTO' => 'https',
        ]);

        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost', json_decode((string) $this->client->getResponse()->getContent(), true)['issuer']);
    }

    public function testDocumentsAreNotCachedAcrossHosts(): void
    {
        $this->document('/.well-known/oauth-authorization-server');
        $headers = $this->client->getResponse()->headers;

        self::assertStringContainsString('private', (string) $headers->get('Cache-Control'));
        self::assertSame('Host', $headers->get('Vary'));
        self::assertSame('*', $headers->get('Access-Control-Allow-Origin'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function preflightUrls(): iterable
    {
        foreach ([
            '/oauth/register', '/oauth/token', '/oauth/revoke',
            '/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/mcp',
            '/.well-known/oauth-authorization-server', '/.well-known/oauth-authorization-server/mcp',
        ] as $url) {
            yield $url => [$url];
        }
    }

    #[DataProvider('preflightUrls')]
    public function testCorsPreflightNeedsNoLogin(string $url): void
    {
        $this->client->request('OPTIONS', $url, server: ['HTTP_ORIGIN' => 'https://inspector.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST']);

        self::assertResponseStatusCodeSame(204);
        $headers = $this->client->getResponse()->headers;
        self::assertSame('*', $headers->get('Access-Control-Allow-Origin'));
        self::assertStringContainsString('POST', (string) $headers->get('Access-Control-Allow-Methods'));
        self::assertStringContainsString('Authorization', (string) $headers->get('Access-Control-Allow-Headers'));
    }

    public function testDocumentsAreHiddenWhileMcpIsDisabled(): void
    {
        $this->factory->settings(['mcpAccess' => ExternalAccess::Disabled]);

        foreach ([...self::protectedResourceUrls(), ...self::authorizationServerUrls()] as [$url]) {
            $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(404, $url);
        }
    }

    /**
     * @return array<string,mixed>
     */
    private function document(string $url): array
    {
        $this->client->request('GET', $url);
        self::assertResponseIsSuccessful();
        self::assertSame('application/json', $this->client->getResponse()->headers->get('Content-Type'));

        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
    }
}
