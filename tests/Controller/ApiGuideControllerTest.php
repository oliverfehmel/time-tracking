<?php

namespace App\Tests\Controller;

use App\Entity\ExternalAccess;
use App\Tests\Support\FunctionalTestCase;

final class ApiGuideControllerTest extends FunctionalTestCase
{
    public function testGuideShowsTheApiBaseUrl(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Everyone]);
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/api');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('http://localhost/api/v1', (string) $this->client->getResponse()->getContent());
    }

    public function testMcpAddressOnlyWhenTheUserMayUseMcp(): void
    {
        $this->factory->settings(['mcpAccess' => ExternalAccess::Admins]);

        $this->loginAs($this->factory->user());
        $this->client->request('GET', '/api');
        self::assertStringNotContainsString('claude mcp add', (string) $this->client->getResponse()->getContent());

        $this->loginAs($this->factory->admin());
        $this->client->request('GET', '/api');
        self::assertStringContainsString('claude mcp add --transport http time-tracking http://localhost/mcp', (string) $this->client->getResponse()->getContent());
    }

    public function testSwaggerUiNeedsLogin(): void
    {
        $this->client->request('GET', '/api/docs');
        self::assertResponseRedirects('/login');

        $this->loginAs($this->factory->user());
        $this->client->request('GET', '/api/docs');
        self::assertResponseIsSuccessful();
    }

    public function testAnonymousVisitorIsSentToLogin(): void
    {
        $this->client->request('GET', '/api');

        self::assertResponseRedirects('/login');
    }
}
