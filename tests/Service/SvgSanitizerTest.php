<?php

namespace App\Tests\Service;

use App\Service\DomainRuleViolation;
use App\Service\SvgSanitizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SvgSanitizerTest extends TestCase
{
    private const string OPEN  = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 10 10">';
    private const string CLOSE = '</svg>';

    /**
     * Payloads that must not survive, with a marker that may not appear in the output.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function attacks(): iterable
    {
        yield 'script element'                 => ['<script>alert(1)</script>', 'alert'];
        yield 'script in CDATA'                => ['<script><![CDATA[alert(1)]]></script>', 'alert'];
        yield 'event handler'                  => ['<rect width="1" height="1" onload="alert(1)"/>', 'alert'];
        yield 'event handler, mixed case'      => ['<rect width="1" height="1" OnClick="alert(1)"/>', 'alert'];
        yield 'link with javascript'           => ['<a href="javascript:alert(1)"><rect width="1" height="1"/></a>', 'javascript'];
        yield 'xlink with tab entity'          => ['<a xlink:href="java&#x09;script:alert(1)"><rect width="1" height="1"/></a>', 'script'];
        yield 'animate sets href'              => ['<a><animate attributeName="href" to="javascript:alert(1)"/></a>', 'javascript'];
        yield 'set element'                    => ['<set attributeName="onmouseover" to="alert(1)"/>', 'alert'];
        yield 'foreignObject with HTML'        => ['<foreignObject><body xmlns="http://www.w3.org/1999/xhtml"><img src="x" onerror="alert(1)"/></body></foreignObject>', 'onerror'];
        yield 'HTML element in another namespace' => ['<iframe xmlns="http://www.w3.org/1999/xhtml" src="javascript:alert(1)"/>', 'iframe'];
        yield 'image with external source'     => ['<image href="https://evil.example/x.png" width="1" height="1"/>', 'evil.example'];
        yield 'use with external reference'    => ['<use href="https://evil.example/s.svg#a"/>', 'evil.example'];
        yield 'style with import'              => ['<style>@import url(https://evil.example/x.css);</style>', 'evil.example'];
        yield 'style with external background' => ['<style>rect { fill: url(https://evil.example/p); }</style>', 'evil.example'];
        yield 'style with escaped url'         => ['<style>rect { fill: u\\72l(https://evil.example/p); }</style>', 'evil.example'];
        yield 'style attribute with url'       => ['<rect width="1" height="1" style="fill: url(https://evil.example/p)"/>', 'evil.example'];
        yield 'fill with data url'             => ['<rect width="1" height="1" fill="url(data:image/svg+xml;base64,AAAA)"/>', 'data:'];
        yield 'unterminated url'               => ['<rect width="1" height="1" fill="url(https://evil.example/p"/>', 'evil.example'];
        yield 'xml:base'                       => ['<g xml:base="https://evil.example/"><rect width="1" height="1"/></g>', 'evil.example'];
        yield 'comment'                        => ['<!-- secret --><rect width="1" height="1"/>', 'secret'];
        yield 'processing instruction inside'  => ['<?xml-stylesheet href="https://evil.example/x.css"?><rect width="1" height="1"/>', 'evil.example'];
        yield 'url split by a comment'         => ['<style>rect{fill:ur<!---->l(https://evil.example/p)}</style>', 'evil.example'];
        yield 'import split by a PI'           => ['<style>@imp<?x?>ort "https://evil.example/x.css";</style>', 'evil.example'];
        yield 'url split by CDATA'             => ['<style>rect{fill:ur<![CDATA[l(https://evil.example/p)]]>}</style>', 'evil.example'];
        yield 'image-set in style attribute'   => ['<rect width="1" height="1" style="background-image:image-set(\'https://evil.example/p.png\' 1x)"/>', 'evil.example'];
        yield 'webkit image-set in style'      => ['<style>rect{background:-webkit-image-set("https://evil.example/p.png" 1x)}</style>', 'evil.example'];
        yield 'protocol-relative string'       => ['<style>rect{background:image("//evil.example/p.png")}</style>', 'evil.example'];
        yield 'url hidden by "/*" in a string' => ['<style>rect{content:"/*";background:url(https://evil.example/p)} /*"*/</style>', 'evil.example'];
        yield 'image() with a relative path'   => ['<style>rect{background:image("evil.example.png")}</style>', 'evil.example'];
        yield 'cross-fade()'                   => ['<style>rect{background:cross-fade("evil.example/a.png", "b.png")}</style>', 'evil.example'];
    }

    #[DataProvider('attacks')]
    public function testRemovesWhatCouldRunScriptOrLoadResources(string $payload, string $marker): void
    {
        $clean = new SvgSanitizer()->sanitize(self::OPEN . $payload . self::CLOSE);

        self::assertStringNotContainsStringIgnoringCase($marker, $clean);
        self::assertStringStartsWith('<svg', $clean);
    }

    public function testProcessingInstructionAndDoctypeOutsideTheRootAreDropped(): void
    {
        $svg = '<?xml version="1.0"?><?xml-stylesheet href="https://evil.example/x.css"?>'
            . '<!DOCTYPE svg [<!ENTITY x "harmless">]>' . self::OPEN . '<text>&x;</text>' . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize($svg);

        self::assertStringNotContainsString('evil', $clean);
        self::assertStringNotContainsString('DOCTYPE', $clean);
        self::assertStringContainsString('<text>harmless</text>', $clean);
        self::assertStringStartsWith('<svg', $clean);
    }

    public function testIllustratorExportWithEntitiesIsExpandedAndStaysValid(): void
    {
        $svg = <<<'SVG'
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
                <!ENTITY ns_svg "http://www.w3.org/2000/svg">
                <!ENTITY ns_xlink "http://www.w3.org/1999/xlink">
                <!ENTITY red "#e30613">
            ]>
            <svg version="1.1" xmlns="&ns_svg;" xmlns:xlink="&ns_xlink;" viewBox="0 0 10 10">
              <rect width="10" height="10" fill="&red;"/>
            </svg>
            SVG;

        $clean = new SvgSanitizer()->sanitize($svg);

        self::assertStringContainsString('fill="#e30613"', $clean);
        self::assertStringNotContainsString('&red;', $clean);
        self::assertStringNotContainsString('DOCTYPE', $clean);
        self::assertTrue(new \DOMDocument()->loadXML($clean), 'the stored file must parse again');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupportedDoctypes(): iterable
    {
        yield 'external entity'  => ['<!ENTITY x SYSTEM "file:///etc/passwd">'];
        yield 'parameter entity' => ['<!ENTITY % p "x">'];
        yield 'entity with markup' => ['<!ENTITY x "<script>alert(1)</script>">'];
        yield 'element declaration' => ['<!ELEMENT svg ANY>'];
    }

    #[DataProvider('unsupportedDoctypes')]
    public function testRejectsDoctypesBeyondSimpleTextEntities(string $declaration): void
    {
        $this->expectException(DomainRuleViolation::class);

        new SvgSanitizer()->sanitize('<!DOCTYPE svg [' . $declaration . ']>' . self::OPEN . '<rect width="1" height="1"/>' . self::CLOSE);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hiddenDoctypes(): iterable
    {
        yield 'behind a comment' => ['<!-- <!DOCTYPE x> -->'];
        yield 'behind a PI'      => ['<?x <!DOCTYPE x> ?>'];
    }

    #[DataProvider('hiddenDoctypes')]
    public function testRejectsADoctypeHiddenFromTheEntityStep(string $decoy): void
    {
        $this->expectException(DomainRuleViolation::class);

        new SvgSanitizer()->sanitize($decoy . '<!DOCTYPE svg [<!ENTITY c "#e30613"><!ELEMENT svg ANY>]>' . self::OPEN . '<rect width="1" height="1" fill="&c;"/>' . self::CLOSE);
    }

    public function testHarmlessCssMentioningUrlsOrDataIsKept(): void
    {
        $css = '/* exported from https://example.com */ .metadata:hover{fill:#123456} .a{fill:url(\'#grad\')}';

        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<style>' . $css . '</style>' . self::CLOSE);

        self::assertStringContainsString('.metadata:hover{fill:#123456}', $clean);
        self::assertStringContainsString("url('#grad')", $clean);
    }

    public function testMismatchedQuotesInUrlAreNotAReference(): void
    {
        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<rect width="1" height="1" fill="url(\'&quot;#x\')"/><style>rect{fill:url(\'"#x\')}</style>' . self::CLOSE);

        self::assertStringNotContainsString('#x', $clean);
    }

    public function testRejectsADoctypeStringLeftInTheDocument(): void
    {
        $this->expectException(DomainRuleViolation::class);

        // Accepted by a first run, the second "<!DOCTYPE" would break a later run (CDATA terminator swallowed)
        new SvgSanitizer()->sanitize(self::OPEN . '<text><![CDATA[<!DOCTYPE a> <!DOCTYPE b]]></text>' . self::CLOSE);
    }

    /**
     * Cleaning a cleaned file must change nothing (e.g. when a downloaded logo is uploaded again).
     *
     * @return iterable<string, array{string}>
     */
    public static function acceptedDocuments(): iterable
    {
        foreach (self::attacks() as $name => [$payload]) {
            yield 'after ' . $name => [self::OPEN . $payload . self::CLOSE];
        }
        yield 'entities' => ['<!DOCTYPE svg [<!ENTITY c "#e30613">]>' . self::OPEN . '<rect width="1" height="1" fill="&c;"/><text>&amp; &lt;b&gt;</text>' . self::CLOSE];
        yield 'style with comment and quotes' => [self::OPEN . '<style>/* https://example.com */ .a{fill:url("#g")}</style>' . self::CLOSE];
        yield 'CDATA text' => [self::OPEN . '<text><![CDATA[a < b & c]]></text>' . self::CLOSE];
    }

    #[DataProvider('acceptedDocuments')]
    public function testCleaningIsIdempotent(string $svg): void
    {
        $sanitizer = new SvgSanitizer();
        $once      = $sanitizer->sanitize($svg);

        self::assertSame($once, $sanitizer->sanitize($once));
    }

    public function testFailingRegularExpressionsAreUnsafe(): void
    {
        // Enough unclosed "/*" to exhaust the backtrack limit of the comment check
        $css   = 'rect{font-family:"//evil.example"}' . str_repeat('/* a ', 300000);
        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<style>' . $css . '</style>' . self::CLOSE);

        self::assertStringNotContainsString('evil.example', $clean);
    }

    public function testEntityDeclarationsFollowXml(): void
    {
        $sanitizer = new SvgSanitizer();

        // The first of two declarations counts
        $clean = $sanitizer->sanitize('<!DOCTYPE svg [<!-- colours --><!ENTITY c "#111111"><!ENTITY c "#222222">]>' . self::OPEN . '<rect width="1" height="1" fill="&c;"/>' . self::CLOSE);
        self::assertStringContainsString('fill="#111111"', $clean);

        // A commented-out declaration does not exist, so the reference is undeclared and the file is not well-formed
        try {
            $sanitizer->sanitize('<!DOCTYPE svg [<!-- <!ENTITY c "red"> -->]>' . self::OPEN . '<rect width="1" height="1" fill="&c;"/>' . self::CLOSE);
            self::fail('commented-out entity was used');
        } catch (DomainRuleViolation) {
        }

        // Values cannot contain "<": a declaration broken by "<!--" leaves text behind and is rejected
        try {
            $sanitizer->sanitize('<!DOCTYPE svg [<!ENTITY a "x<!--"><!ENTITY b "-->">]>' . self::OPEN . '<rect width="1" height="1" fill="&a;"/>' . self::CLOSE);
            self::fail('a comment was read inside a quoted value');
        } catch (DomainRuleViolation) {
        }

        // Declaring the predefined entities is allowed in XML (these are the declarations from XML 1.0 section 4.6)
        // and changes nothing
        $subset = '<!ENTITY lt "&#38;#60;"><!ENTITY gt "&#62;"><!ENTITY amp "&#38;#38;"><!ENTITY apos "&#39;"><!ENTITY quot "&#34;">';
        $clean  = $sanitizer->sanitize('<!DOCTYPE svg [' . $subset . ']>' . self::OPEN . '<text>a &gt; b &lt; c &amp; d</text>' . self::CLOSE);
        self::assertStringContainsString('<text>a &gt; b &lt; c &amp; d</text>', $clean);
    }

    public function testRejectsEntitiesThatWouldBlowUpTheDocument(): void
    {
        $this->expectException(DomainRuleViolation::class);

        // About 100 KB referenced 1000 times would expand to 100 MB
        $svg = '<!DOCTYPE svg [<!ENTITY a "' . str_repeat('x', 100_000) . '">]>' . self::OPEN
            . '<text>' . str_repeat('&a;', 1000) . '</text>' . self::CLOSE;

        new SvgSanitizer()->sanitize($svg);
    }

    public function testKeepsATypicalExportedLogo(): void
    {
        // Shaped like an Illustrator/Inkscape export: classes in <style>, gradients, clip paths and filters
        // referenced via url(#id), text
        $svg = self::OPEN . <<<'SVG'
              <defs>
                <style>.cls-1{fill:url(#grad);}.cls-2{fill:#1d1d1b;font-family:Arial;}</style>
                <linearGradient id="grad" x1="0" y1="0" x2="10" y2="0" gradientUnits="userSpaceOnUse">
                  <stop offset="0" stop-color="#e30613"/><stop offset="1" stop-color="#f39200"/>
                </linearGradient>
                <clipPath id="clip"><rect width="10" height="10"/></clipPath>
                <filter id="shadow"><feDropShadow dx="0.2" dy="0.2" stdDeviation="0.1" flood-opacity="0.4"/></filter>
              </defs>
              <title>Company</title>
              <g clip-path="url(#clip)" filter="url(#shadow)">
                <path class="cls-1" d="M0 0h10v10H0z"/>
                <circle cx="5" cy="5" r="3" fill="none" stroke="#fff" stroke-width="0.5"/>
                <text class="cls-2" x="1" y="9" font-size="2">ACME</text>
              </g>
            SVG . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize($svg);

        foreach ([
            'viewBox="0 0 10 10"', '.cls-1{fill:url(#grad);}', 'id="grad"', 'gradientUnits="userSpaceOnUse"',
            'stop-color="#f39200"', 'clip-path="url(#clip)"', 'filter="url(#shadow)"', '<feDropShadow',
            'stdDeviation="0.1"', 'd="M0 0h10v10H0z"', 'stroke-width="0.5"', '>ACME<', '<title>Company</title>',
        ] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notAnSvg(): iterable
    {
        yield 'not well-formed'         => ['<svg xmlns="http://www.w3.org/2000/svg"><rect></svg>'];
        yield 'svg without namespace'   => ['<svg><rect width="1" height="1"/></svg>'];
        yield 'other root element'      => ['<html xmlns="http://www.w3.org/1999/xhtml"><svg xmlns="http://www.w3.org/2000/svg"/></html>'];
        yield 'empty'                   => [''];
    }

    #[DataProvider('notAnSvg')]
    public function testRejectsDocumentsThatAreNotAnSvg(string $content): void
    {
        $this->expectException(DomainRuleViolation::class);

        new SvgSanitizer()->sanitize($content);
    }
}
