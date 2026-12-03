<?php

namespace App\Tests\Support;

use App\Entity\ApiToken;
use App\Entity\ExternalAccess;
use App\Entity\User;
use App\Security\ApiTokenManager;

/**
 * Functional tests against the MCP endpoint: JSON-RPC over the streamable HTTP transport, authenticated with a
 * personal API token (OAuth tokens are covered by the OAuth flow tests). The MCP server is switched on for everybody.
 */
abstract class McpTestCase extends FunctionalTestCase
{
    private ?string $bearer    = null;
    private ?string $sessionId = null;
    private int $requestId     = 0;

    /** Accept-Language of the following requests: German unless a test asks for another one (null: an empty header, which counts as none — Request::create() always sends one) */
    private ?string $language = 'de';

    protected function setUp(): void
    {
        parent::setUp();
        $this->factory->settings(['mcpAccess' => ExternalAccess::Everyone]);
    }

    /**
     * Authenticates the following requests as $user with a fresh token and opens an MCP session.
     */
    protected function actAs(User $user, string $scope = ApiToken::SCOPE_READ_WRITE): User
    {
        [, $plain] = static::getContainer()->get(ApiTokenManager::class)->create($user, 'mcp test', $scope, null);
        $this->withBearer($plain);
        $this->initialize();

        return $user;
    }

    protected function withBearer(?string $token): void
    {
        $this->bearer    = $token;
        $this->sessionId = null;
    }

    protected function withLanguage(?string $language): void
    {
        $this->language = $language;
    }

    protected function initialize(): void
    {
        $response = $this->rpc('initialize', [
            'protocolVersion' => '2025-06-18',
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'phpunit', 'version' => '1.0'],
        ]);
        self::assertArrayHasKey('result', $response, json_encode($response));

        $this->sessionId = $this->client->getResponse()->headers->get('Mcp-Session-Id');
        $this->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']);
    }

    /**
     * @param array<string,mixed> $params
     * @return array<string,mixed> the JSON-RPC response
     */
    protected function rpc(string $method, array $params = []): array
    {
        $this->send(['jsonrpc' => '2.0', 'id' => ++$this->requestId, 'method' => $method, 'params' => $params === [] ? new \stdClass() : $params]);

        return $this->decode();
    }

    /**
     * Calls a tool and returns its structured result; fails if the tool reported an error.
     *
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    protected function callTool(string $name, array $arguments = []): array
    {
        $result = $this->toolResult($name, $arguments);
        self::assertFalse($result['isError'] ?? false, sprintf('Tool %s failed: %s', $name, json_encode($result, JSON_UNESCAPED_UNICODE)));

        return $result['structuredContent'] ?? json_decode($result['content'][0]['text'], true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Calls a tool that is expected to fail and returns the error text.
     *
     * @param array<string,mixed> $arguments
     */
    protected function toolError(string $name, array $arguments = []): string
    {
        $result = $this->toolResult($name, $arguments);
        self::assertTrue($result['isError'] ?? false, sprintf('Tool %s did not fail: %s', $name, json_encode($result, JSON_UNESCAPED_UNICODE)));

        return $result['content'][0]['text'];
    }

    /**
     * @return list<string>
     */
    protected function toolNames(): array
    {
        $response = $this->rpc('tools/list');
        self::assertArrayHasKey('result', $response, json_encode($response));

        return array_map(static fn(array $tool) => $tool['name'], $response['result']['tools']);
    }

    /**
     * @param array<string,mixed> $arguments
     * @return array<string,mixed>
     */
    private function toolResult(string $name, array $arguments): array
    {
        $response = $this->rpc('tools/call', ['name' => $name, 'arguments' => $arguments === [] ? new \stdClass() : $arguments]);
        self::assertArrayHasKey('result', $response, json_encode($response));

        return $response['result'];
    }

    /**
     * @param array<string,mixed> $message
     */
    protected function send(array $message): void
    {
        $server = [
            'HTTP_ACCEPT'  => 'application/json, text/event-stream',
            'CONTENT_TYPE' => 'application/json',
        ];
        // Request::create() would add an English Accept-Language; an empty header counts as none
        $server['HTTP_ACCEPT_LANGUAGE'] = $this->language ?? '';
        if ($this->bearer !== null) {
            $server['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->bearer;
        }
        if ($this->sessionId !== null) {
            $server['HTTP_MCP_SESSION_ID']       = $this->sessionId;
            $server['HTTP_MCP_PROTOCOL_VERSION'] = '2025-06-18';
        }

        $this->client->request('POST', '/mcp', [], [], $server, json_encode($message, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string,mixed>
     */
    private function decode(): array
    {
        $response = $this->client->getResponse();
        $body     = (string) $response->getContent();

        // Streamed answers arrive as server-sent events: the JSON-RPC message is in the last "data:" line
        if (str_starts_with((string) $response->headers->get('Content-Type'), 'text/event-stream')) {
            preg_match_all('/^data: (.*)$/m', $body, $matches);
            $body = (string) end($matches[1]);
        }

        self::assertNotSame('', $body, sprintf('Empty MCP response (%d)', $response->getStatusCode()));

        return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
    }
}
