<?php

namespace App\Tests\Mcp;

use App\Entity\ApiToken;
use App\Entity\ExternalAccess;
use App\Tests\Support\McpTestCase;

final class McpEndpointTest extends McpTestCase
{
    public function testWithoutTokenPointsToTheProtectedResourceMetadata(): void
    {
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        $response = $this->client->getResponse();
        self::assertSame(401, $response->getStatusCode());
        self::assertSame(
            'Bearer resource_metadata="http://localhost/.well-known/oauth-protected-resource/mcp"',
            $response->headers->get('WWW-Authenticate'),
        );
    }

    public function testInvalidTokenIsRejected(): void
    {
        $this->withBearer('tto_' . str_repeat('0', 64));
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('error="invalid_token"', (string) $this->client->getResponse()->headers->get('WWW-Authenticate'));
    }

    public function testRegularUsersDoNotSeeAdminTools(): void
    {
        $this->actAs($this->factory->user());

        $names = $this->toolNames();

        self::assertContains('get_status', $names);
        self::assertContains('stop_timer', $names);
        self::assertNotContains('admin_list_users', $names);
        self::assertSame([], array_values(array_filter($names, static fn(string $n) => str_starts_with($n, 'admin_'))));

        $response = $this->rpc('tools/call', ['name' => 'admin_list_users', 'arguments' => new \stdClass()]);
        self::assertArrayHasKey('error', $response);
    }

    public function testAdminsSeeAdminTools(): void
    {
        $this->actAs($this->factory->admin());

        $names = $this->toolNames();

        self::assertContains('admin_list_users', $names);
        self::assertContains('admin_approve_absence_request', $names);
        self::assertContains('get_status', $names);
    }

    public function testDisabledMcpRejectsEveryone(): void
    {
        $user = $this->factory->user();
        $this->factory->settings(['mcpAccess' => ExternalAccess::Disabled]);
        [, $plain] = static::getContainer()->get(\App\Security\ApiTokenManager::class)->create($user, 'x', ApiToken::SCOPE_READ_WRITE, null);
        $this->withBearer($plain);

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertStringContainsString('deaktiviert', json_decode((string) $this->client->getResponse()->getContent(), true)['error']['message']);
    }

    public function testAdminsOnlyMode(): void
    {
        $this->factory->settings(['mcpAccess' => ExternalAccess::Admins]);
        $manager = static::getContainer()->get(\App\Security\ApiTokenManager::class);
        [, $userToken]  = $manager->create($this->factory->user(), 'x', ApiToken::SCOPE_READ_WRITE, null);
        [, $adminToken] = $manager->create($this->factory->admin(), 'x', ApiToken::SCOPE_READ_WRITE, null);

        $this->withBearer($userToken);
        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
        self::assertSame(403, $this->client->getResponse()->getStatusCode());

        $this->withBearer($adminToken);
        $this->initialize();
        self::assertContains('get_status', $this->toolNames());
    }

    public function testReadOnlyTokenCannotWrite(): void
    {
        $this->actAs($this->factory->user(), ApiToken::SCOPE_READ);

        self::assertFalse($this->callTool('get_status')['permissions']['write']);
        self::assertStringContainsString('nur lesen', $this->toolError('start_timer'));
    }
}
