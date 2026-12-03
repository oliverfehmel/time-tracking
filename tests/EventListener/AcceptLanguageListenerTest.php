<?php

namespace App\Tests\EventListener;

use App\EventListener\AcceptLanguageListener;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class AcceptLanguageListenerTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function locales(): iterable
    {
        yield 'no header, default en'      => ['en', null, 'en'];
        yield 'no header, default de'      => ['de', null, 'de'];
        yield 'german requested'           => ['en', 'de-DE,de;q=0.9', 'de'];
        yield 'english requested'          => ['de', 'en-US', 'en'];
        yield 'unsupported, default en'    => ['en', 'fr-FR', 'en'];
        yield 'unsupported, default de'    => ['de', 'fr-FR', 'de'];
        yield 'wildcard uses default'      => ['en', '*', 'en'];
        yield 'second choice is supported' => ['de', 'fr-FR,en;q=0.5', 'en'];
    }

    #[DataProvider('locales')]
    public function testLocaleFromAcceptLanguage(string $default, ?string $header, string $expected): void
    {
        foreach (['/api/v1/me', '/mcp'] as $path) {
            $request = Request::create($path, 'POST');
            $request->headers->remove('Accept-Language');
            if ($header !== null) {
                $request->headers->set('Accept-Language', $header);
            }

            new AcceptLanguageListener($default)($this->event($request));

            self::assertSame($expected, $request->getLocale(), $path);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function otherPaths(): iterable
    {
        yield 'api guide'      => ['/api/docs'];
        yield 'web ui'         => ['/profile'];
        yield 'similar prefix' => ['/mcpx'];
        yield 'oauth consent'  => ['/oauth/authorize'];
    }

    #[DataProvider('otherPaths')]
    public function testLocaleIsOnlySetForApiAndMcpRequests(string $path): void
    {
        $request = Request::create($path, server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $request->setLocale('de');

        new AcceptLanguageListener('de')($this->event($request));

        self::assertSame('de', $request->getLocale());
    }

    public function testSubRequestsKeepTheirLocale(): void
    {
        $request = Request::create('/mcp', 'POST', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $request->setLocale('de');

        new AcceptLanguageListener('de')(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::SUB_REQUEST));

        self::assertSame('de', $request->getLocale());
    }

    private function event(Request $request): RequestEvent
    {
        return new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
