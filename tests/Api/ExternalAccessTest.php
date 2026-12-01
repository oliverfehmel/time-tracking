<?php

namespace App\Tests\Api;

use App\Entity\ApiToken;
use App\Entity\ExternalAccess;
use App\Entity\Settings;
use App\Tests\Support\ApiTestCase;

/**
 * The general settings decide who may use the REST API and the MCP server.
 */
final class ExternalAccessTest extends ApiTestCase
{
    public function testDisabledApiRejectsEveryToken(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled]);
        $this->actAs($this->factory->admin());

        $this->api('GET', '/api/v1/me');
        $this->assertProblem(403, 'api_disabled');

        $this->api('POST', '/api/v1/timer/start');
        $this->assertProblem(403, 'api_disabled');
    }

    public function testAdminsOnlyApi(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Admins]);
        $userToken  = $this->tokenFor($this->factory->user());
        $adminToken = $this->tokenFor($this->factory->admin());

        $this->withToken($userToken);
        $this->api('GET', '/api/v1/me');
        $this->assertProblem(403, 'api_disabled');

        $this->withToken($adminToken);
        $this->api('GET', '/api/v1/me');
        $this->assertStatus(200);
    }

    public function testDisabledApiIsReportedBeforeTheReadOnlyScope(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled]);
        $this->actAs($this->factory->user(), ApiToken::SCOPE_READ);

        $this->api('POST', '/api/v1/timer/start');
        $this->assertProblem(403, 'api_disabled');
    }

    public function testProfilePageWithoutAnyExternalAccess(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Disabled]);
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/profile/api-tokens');
        self::assertSelectorExists('[data-testid="access-disabled"]');
        self::assertSelectorNotExists('#connected-apps');

        $this->client->request('POST', '/profile/api-tokens', ['api_token_create' => ['name' => 'x', 'scope' => 'read', 'validity' => '30']]);
        self::assertResponseRedirects('/profile/api-tokens');
        self::assertSame(0, $this->em->getRepository(ApiToken::class)->count([]));
    }

    public function testProfilePageWithMcpOnly(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Everyone]);
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/profile/api-tokens');

        self::assertSelectorNotExists('[data-testid="access-disabled"]');
        self::assertSelectorTextContains('.alert-info', 'MCP');
        self::assertSelectorTextContains('[data-testid="mcp-url"]', 'http://localhost/mcp');
    }

    public function testGuideExplainsMcpOnlyWhenAllowed(): void
    {
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/api');
        self::assertSelectorNotExists('[data-testid="mcp-guide"]');
        self::assertSelectorNotExists('[data-testid="api-disabled"]');
    }

    public function testGuideWithMcpAndWithoutApi(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Everyone]);
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/api');

        self::assertSelectorExists('[data-testid="api-disabled"]');
        self::assertSelectorTextContains('[data-testid="mcp-guide"]', 'http://localhost/mcp');
    }

    public function testAdminChangesTheAccessSettings(): void
    {
        $this->loginAs($this->factory->admin());

        $crawler = $this->client->request('GET', '/settings');
        self::assertSelectorExists('select[name="settings[apiAccess]"]');
        $form = $crawler->filter('form')->form();
        $form['settings[apiAccess]'] = ExternalAccess::Admins->value;
        $form['settings[mcpAccess]'] = ExternalAccess::Everyone->value;
        $this->client->submit($form);

        $settings = $this->em->getRepository(Settings::class)->findOneBy([]);
        $this->em->refresh($settings);
        self::assertSame(ExternalAccess::Admins, $settings->getApiAccess());
        self::assertSame(ExternalAccess::Everyone, $settings->getMcpAccess());
    }
}
