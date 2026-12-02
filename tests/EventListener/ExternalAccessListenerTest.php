<?php

namespace App\Tests\EventListener;

use App\Entity\ExternalAccess;
use App\EventListener\ExternalAccessListener;
use App\Tests\Support\ApiTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * The settings apiAccess / mcpAccess decide who may use the REST API and the MCP server: every combination of
 * access path, setting and role.
 */
final class ExternalAccessListenerTest extends ApiTestCase
{
    /**
     * @return iterable<string, array{ExternalAccess, bool, bool}>
     */
    public static function matrix(): iterable
    {
        foreach (ExternalAccess::cases() as $access) {
            foreach (['user' => false, 'admin' => true] as $role => $isAdmin) {
                $allowed = match ($access) {
                    ExternalAccess::Disabled => false,
                    ExternalAccess::Admins   => $isAdmin,
                    ExternalAccess::Everyone => true,
                };
                yield sprintf('%s, %s', $access->value, $role) => [$access, $isAdmin, $allowed];
            }
        }
    }

    #[DataProvider('matrix')]
    public function testRestApi(ExternalAccess $access, bool $isAdmin, bool $allowed): void
    {
        // The other path is switched the opposite way, so the test fails if the listener mixes them up
        $this->factory->settings(['apiAccess' => $access, 'mcpAccess' => $allowed ? ExternalAccess::Disabled : ExternalAccess::Everyone]);
        $this->actAs($isAdmin ? $this->factory->admin() : $this->factory->user());

        $this->api('GET', '/api/v1/me', headers: ['Accept-Language' => 'en']);

        if ($allowed) {
            $this->assertStatus(200);
        } else {
            $body = $this->assertProblem(403, 'api_disabled');
            self::assertSame('Your organisation has disabled REST API access for you.', $body['detail']);
        }
    }

    #[DataProvider('matrix')]
    public function testMcpServer(ExternalAccess $access, bool $isAdmin, bool $allowed): void
    {
        $this->factory->settings(['mcpAccess' => $access, 'apiAccess' => $allowed ? ExternalAccess::Disabled : ExternalAccess::Everyone]);
        $token = $this->tokenFor($isAdmin ? $this->factory->admin() : $this->factory->user());

        $this->client->request('POST', '/mcp', [], [], [
            'HTTP_ACCEPT'        => 'application/json, text/event-stream',
            'CONTENT_TYPE'       => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
        ], json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => '2025-06-18',
            'capabilities'    => new \stdClass(),
            'clientInfo'      => ['name' => 'phpunit', 'version' => '1.0'],
        ]], JSON_THROW_ON_ERROR));

        $response = $this->client->getResponse();
        if ($allowed) {
            self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        } else {
            self::assertSame(403, $response->getStatusCode());
            $body = json_decode((string) $response->getContent(), true);
            // The language of MCP messages is not settled yet (#37): only the error itself is checked
            self::assertSame(['2.0', null, -32001], [$body['jsonrpc'], $body['id'], $body['error']['code']]);
            $translator = static::getContainer()->get('translator');
            foreach (['de', 'en'] as $locale) {
                // defines() ignores fallbacks: a missing key would otherwise come back as the German fallback text or
                // as the key itself, and still match
                self::assertTrue($translator->getCatalogue($locale)->defines('oauth.error.mcp_disabled'), $locale);
            }
            self::assertContains($body['error']['message'], [
                $translator->trans('oauth.error.mcp_disabled', [], null, 'de'),
                $translator->trans('oauth.error.mcp_disabled', [], null, 'en'),
            ], 'a translated text, in either language');
        }
    }

    public function testWebUiIsNotAffected(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Disabled]);
        $this->loginAs($this->factory->user());

        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
    }

    public function testSubRequestsAreNotChecked(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Disabled]);
        $user = $this->factory->user();
        static::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'api', $user->getRoles()));
        $listener = static::getContainer()->get(ExternalAccessListener::class);

        $sub = new RequestEvent(static::$kernel, Request::create('/mcp', 'POST'), HttpKernelInterface::SUB_REQUEST);
        $listener($sub);
        self::assertNull($sub->getResponse());

        // The same request as main request is rejected
        $main = new RequestEvent(static::$kernel, Request::create('/mcp', 'POST'), HttpKernelInterface::MAIN_REQUEST);
        $listener($main);
        self::assertSame(403, $main->getResponse()?->getStatusCode());
    }

    public function testRequestsWithoutAuthenticatedUserAreLeftToTheFirewall(): void
    {
        $this->factory->settings(['apiAccess' => ExternalAccess::Disabled, 'mcpAccess' => ExternalAccess::Disabled]);
        static::getContainer()->get('security.token_storage')->setToken(null);
        $listener = static::getContainer()->get(ExternalAccessListener::class);

        // Called directly: over HTTP the firewall answers such requests before this listener runs
        foreach (['/api/v1/me', '/mcp'] as $path) {
            $event = new RequestEvent(static::$kernel, Request::create($path, 'POST'), HttpKernelInterface::MAIN_REQUEST);
            $listener($event);
            self::assertNull($event->getResponse(), $path);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function mcpPaths(): iterable
    {
        yield 'endpoint'       => ['/mcp', true];
        yield 'below endpoint' => ['/mcp/sse', true];
        yield 'similar prefix' => ['/mcpx', false];
        yield 'oauth metadata' => ['/.well-known/oauth-protected-resource/mcp', false];
        yield 'other page'     => ['/profile', false];
    }

    #[DataProvider('mcpPaths')]
    public function testIsMcpRequest(string $path, bool $expected): void
    {
        self::assertSame($expected, ExternalAccessListener::isMcpRequest(Request::create($path)));
    }
}
