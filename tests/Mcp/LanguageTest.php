<?php

namespace App\Tests\Mcp;

use App\Entity\ApiToken;
use App\Entity\ExternalAccess;
use App\Security\ApiTokenManager;
use App\Tests\Support\McpTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * MCP messages are in the language of the HTTP request's Accept-Language header (de/en), like the REST API, otherwise
 * in the default locale: tool errors, rule violations, and the 401/403 answers of the endpoint.
 */
final class LanguageTest extends McpTestCase
{
    /**
     * @return iterable<string, array{string|null, string}>
     */
    public static function languages(): iterable
    {
        yield 'german'                => ['de-DE,de;q=0.9', 'de'];
        yield 'english'               => ['en-US,en;q=0.8', 'en'];
        yield 'second choice english' => ['fr-FR,en;q=0.5', 'en'];
        yield 'unsupported'           => ['fr-FR', 'default'];
        yield 'empty header'          => [null, 'default'];
    }

    #[DataProvider('languages')]
    public function testToolErrors(?string $header, string $locale): void
    {
        $locale = $this->resolve($locale);
        $this->factory->absenceType('mcp-lang');
        $this->actAs($this->factory->user());
        $this->withLanguage($header);

        self::assertSame(
            $this->trans('mcp.error.invalid_date', $locale, ['%value%' => '24.12.2026']),
            $this->toolError('list_holidays', ['from' => '24.12.2026']),
        );
        self::assertSame(
            $this->trans('absence.request.end_before_start', $locale) . ' (end_before_start)',
            $this->toolError('request_absence', ['type' => 'mcp-lang', 'startDate' => '2026-11-11', 'endDate' => '2026-11-09']),
            'a rule violation of a service',
        );
    }

    public function testEveryCallOfABatchIsInTheRequestsLanguage(): void
    {
        $this->actAs($this->factory->user());
        $this->withLanguage('en');

        $this->send([
            ['jsonrpc' => '2.0', 'id' => 101, 'method' => 'tools/call', 'params' => ['name' => 'list_holidays', 'arguments' => ['from' => 'x1']]],
            ['jsonrpc' => '2.0', 'id' => 102, 'method' => 'tools/call', 'params' => ['name' => 'list_holidays', 'arguments' => ['from' => 'x2']]],
        ]);

        $body = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString(json_encode($this->trans('mcp.error.invalid_date', 'en', ['%value%' => 'x1'])), $body);
        self::assertStringContainsString(json_encode($this->trans('mcp.error.invalid_date', 'en', ['%value%' => 'x2'])), $body);
    }

    #[DataProvider('languages')]
    public function testAuthenticationRequired(?string $header, string $locale): void
    {
        $this->withLanguage($header);

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame($this->trans('mcp.error.authentication_required', $this->resolve($locale)), $this->errorMessage());
    }

    #[DataProvider('languages')]
    public function testDisabledMcp(?string $header, string $locale): void
    {
        $user = $this->factory->user();
        $this->factory->settings(['mcpAccess' => ExternalAccess::Disabled]);
        [, $plain] = static::getContainer()->get(ApiTokenManager::class)->create($user, 'x', ApiToken::SCOPE_READ_WRITE, null);
        $this->withBearer($plain);
        $this->withLanguage($header);

        $this->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);

        self::assertSame(403, $this->client->getResponse()->getStatusCode());
        self::assertSame($this->trans('oauth.error.mcp_disabled', $this->resolve($locale)), $this->errorMessage());
    }

    public function testMailsStayInTheDefaultLanguage(): void
    {
        // The caller's language is not the recipients': admins get the new request, the requester the decision
        $requester = $this->factory->user(name: 'Ben Berg');
        $admin     = $this->factory->admin();
        $this->factory->absenceType('mcp-lang-mail');
        $default = $this->resolve('default');
        $other   = $default === 'de' ? 'en' : 'de';

        // Both tokens before the first request: the kernel reboots between requests
        [, $adminToken] = static::getContainer()->get(ApiTokenManager::class)->create($admin, 'x', ApiToken::SCOPE_READ_WRITE, null);
        $this->withLanguage($other);
        $this->actAs($requester);
        $id = $this->callTool('request_absence', ['type' => 'mcp-lang-mail', 'startDate' => '2030-03-04', 'endDate' => '2030-03-05'])['request']['id'];
        $this->assertLastMailIn(1, $default, 'email.absence_created.subject', ['user' => 'Ben Berg', 'start' => '04.03.2030', 'end' => '05.03.2030'], 'email.absence_created.title');

        $this->withBearer($adminToken);
        $this->initialize();
        $this->callTool('admin_approve_absence_request', ['id' => $id]);
        $this->assertLastMailIn(2, $default, 'email.absence_approved.subject', ['range' => '04.03.2030 - 05.03.2030'], 'email.absence_approved.title');
    }

    /**
     * @param array<string,string> $parameters
     */
    private function assertLastMailIn(int $count, string $locale, string $subjectKey, array $parameters, string $titleKey): void
    {
        self::assertQueuedEmailCount($count);
        $email = self::getMailerMessage($count - 1);
        self::assertSame($this->trans($subjectKey, $locale, $parameters), $email->getSubject());
        self::assertSame($locale, $email->getLocale());
        self::assertStringContainsString($this->trans($titleKey, $locale), (string) $email->getHtmlBody());
    }

    public function testTheTextsDifferBetweenTheLanguages(): void
    {
        // Otherwise the tests above could not tell the languages apart
        foreach (['mcp.error.invalid_date', 'absence.request.end_before_start', 'mcp.error.authentication_required', 'oauth.error.mcp_disabled'] as $key) {
            self::assertNotSame($this->trans($key, 'de'), $this->trans($key, 'en'), $key);
        }
    }

    private function errorMessage(): string
    {
        return json_decode((string) $this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR)['error']['message'];
    }

    private function resolve(string $locale): string
    {
        return $locale === 'default' ? static::getContainer()->getParameter('kernel.default_locale') : $locale;
    }

    /**
     * @param array<string,string> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        $translator = static::getContainer()->get('translator');
        self::assertTrue($translator->getCatalogue($locale)->defines($key), sprintf('%s missing in %s', $key, $locale));

        return $translator->trans($key, $parameters, null, $locale);
    }
}
