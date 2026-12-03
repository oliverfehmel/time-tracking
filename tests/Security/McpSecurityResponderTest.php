<?php

namespace App\Tests\Security;

use App\Security\McpSecurityResponder;
use App\Tests\Support\McpTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

/**
 * 401 and 403 responses of the `mcp` firewall: JSON-RPC errors, and a challenge that points MCP clients to the
 * protected resource metadata (RFC 9728) so they can start the OAuth flow.
 */
final class McpSecurityResponderTest extends McpTestCase
{
    private const string METADATA = 'http://localhost/.well-known/oauth-protected-resource/mcp';

    public function testMissingTokenPointsToTheMetadata(): void
    {
        $this->withLanguage('en');
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        $response = $this->client->getResponse();
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer resource_metadata="' . self::METADATA . '"', $response->headers->get('WWW-Authenticate'));
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Authentication required.']],
            json_decode((string) $response->getContent(), true),
        );
    }

    public function testInvalidTokenAddsTheErrorToTheChallenge(): void
    {
        $this->withBearer('tt_' . str_repeat('0', 64));

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        $response = $this->client->getResponse();
        self::assertSame(401, $response->getStatusCode());
        self::assertSame('Bearer resource_metadata="' . self::METADATA . '", error="invalid_token"', $response->headers->get('WWW-Authenticate'));
        self::assertSame(-32001, json_decode((string) $response->getContent(), true)['error']['code']);
    }

    public function testTheMetadataUrlFromTheChallengeServesTheDocument(): void
    {
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
        preg_match('/resource_metadata="([^"]+)"/', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'), $m);

        $this->client->request('GET', $m[1]);

        self::assertResponseIsSuccessful();
        self::assertSame('http://localhost/mcp', json_decode((string) $this->client->getResponse()->getContent(), true)['resource']);
    }

    public function testAccessDeniedIsAJsonRpcErrorWithoutChallenge(): void
    {
        $responder = static::getContainer()->get(McpSecurityResponder::class);

        $request   = Request::create('/mcp', 'POST');
        $request->setLocale('en');

        $response = $responder->handle($request, new AccessDeniedException());

        self::assertSame(403, $response->getStatusCode());
        self::assertFalse($response->headers->has('WWW-Authenticate'));
        self::assertSame(
            ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32001, 'message' => 'Access denied.']],
            json_decode((string) $response->getContent(), true),
        );

        $request->setLocale('de');
        self::assertSame('Zugriff verweigert.', json_decode((string) $responder->handle($request, new AccessDeniedException())->getContent(), true)['error']['message']);
    }
}
