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
    /** Something to draw, so that a payload which is removed completely does not leave an empty (rejected) logo */
    private const string DRAWING = '<rect width="1" height="1"/>';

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
        yield 'style attribute with url'       => ['<rect width="1" height="1" style="fill: url(https://evil.example/p)"/>', 'evil.example'];
        yield 'fill with data url'             => ['<rect width="1" height="1" fill="url(data:image/svg+xml;base64,AAAA)"/>', 'data:'];
        yield 'unterminated url'               => ['<rect width="1" height="1" fill="url(https://evil.example/p"/>', 'evil.example'];
        yield 'xml:base'                       => ['<g xml:base="https://evil.example/"><rect width="1" height="1"/></g>', 'evil.example'];
        yield 'gradient linking another file'  => ['<linearGradient id="g" xlink:href="https://evil.example/g.svg#a"/>', 'evil.example'];
        yield 'gradient with script link'      => ['<radialGradient id="g" href="javascript:alert(1)"/>', 'javascript'];
        yield 'reference with more behind it'  => ['<linearGradient id="g" xlink:href="#a&#10;javascript:alert(1)"/>', 'javascript'];
        yield 'reference on a shape'           => ['<circle r="1" xlink:href="#evil"/>', '#evil'];
        yield 'unknown xml:space value'        => ['<text xml:space="evil">a</text>', 'evil'];
        yield 'unsafe startOffset'             => ['<defs><path id="c" d="M0 0h9"/></defs><text><textPath href="#c" startOffset="url(https://evil.example/x)">A</textPath></text>', 'evil.example'];
        yield 'script in method'               => ['<defs><path id="c" d="M0 0h9"/></defs><text><textPath href="#c" method="javascript:alert(1)">A</textPath></text>', 'javascript'];
        yield 'handler next to a namespaced twin' => ['<rect xmlns:x="urn:x" width="1" height="1" onload="alert(1)" x:onload=""/>', 'alert'];
        yield 'namespaced twin first'          => ['<rect xmlns:x="urn:x" width="1" height="1" x:onload="alert(1)" onload=""/>', 'alert'];
        yield 'external href before data'      => ['<image width="1" height="1" href="https://evil.example/x.png" xlink:href="data:image/png;base64,AAAA"/>', 'evil.example'];
        yield 'DEL before a reference'         => ["<rect width=\"1\" height=\"1\" fill=\"url('\x7f#a')\"/>", "\x7f"];
        yield 'unsafe content of a link in text' => ['<text>a<a><a href="javascript:alert(1)"><tspan onclick="alert(1)">x</tspan><script>alert(1)</script><animate attributeName="href" to="javascript:alert(1)"/></a></a></text>', 'alert'];
        yield 'comment and PI in a link in text' => ['<text>a<a href="#x"><!-- secret --><?secret?>b</a></text>', 'secret'];
        yield 'link with a namespaced twin'    => ['<a xmlns:x="urn:x" onclick="alert(1)" x:onclick=""><rect width="1" height="1"/></a>', 'alert'];
        yield 'comment'                        => ['<!-- secret --><rect width="1" height="1"/>', 'secret'];
        yield 'processing instruction inside'  => ['<?xml-stylesheet href="https://evil.example/x.css"?><rect width="1" height="1"/>', 'evil.example'];
        yield 'image-set in style attribute'   => ['<rect width="1" height="1" style="background-image:image-set(\'https://evil.example/p.png\' 1x)"/>', 'evil.example'];
    }

    #[DataProvider('attacks')]
    public function testRemovesWhatCouldRunScriptOrLoadResources(string $payload, string $marker): void
    {
        $clean = new SvgSanitizer()->sanitize(self::OPEN . $payload . self::DRAWING . self::CLOSE);

        self::assertStringNotContainsStringIgnoringCase($marker, $clean);
        self::assertStringStartsWith('<svg', $clean);
    }

    /**
     * A stylesheet that would load something rejects the whole file (dropping it would change all its colours).
     *
     * @return iterable<string, array{string}>
     */
    public static function unsafeStylesheets(): iterable
    {
        yield 'import'                       => ['@import url(https://evil.example/x.css);'];
        yield 'external background'          => ['rect { fill: url(https://evil.example/p); }'];
        yield 'escaped url'                  => ['rect { fill: u\\72l(https://evil.example/p); }'];
        yield 'url split by a comment'       => ['rect{fill:ur<!---->l(https://evil.example/p)}'];
        yield 'import split by a PI'         => ['@imp<?x?>ort "https://evil.example/x.css";'];
        yield 'url split by CDATA'           => ['rect{fill:ur<![CDATA[l(https://evil.example/p)]]>}'];
        yield 'webkit image-set'             => ['rect{background:-webkit-image-set("https://evil.example/p.png" 1x)}'];
        yield 'protocol-relative string'     => ['rect{background:image("//evil.example/p.png")}'];
        yield 'url hidden by "/*"'           => ['rect{content:"/*";background:url(https://evil.example/p)} /*"*/'];
        yield 'image() with a relative path' => ['rect{background:image("evil.example.png")}'];
        yield 'cross-fade()'                 => ['rect{background:cross-fade("evil.example/a.png", "b.png")}'];
        yield 'mismatched quotes in url'     => ['rect{fill:url(\'"#x\')}'];
        yield 'DEL before a reference'       => ["@font-face{font-family:X;src:url(\"\x7f#a\")} text{font-family:X}"];
        yield 'embedded font'                => ['@font-face{font-family:X;src:url(data:font/woff2;base64,AAAA)} .a{fill:red}'];
    }

    #[DataProvider('unsafeStylesheets')]
    public function testRejectsAnUnsafeStylesheet(string $css): void
    {
        try {
            new SvgSanitizer()->sanitize(self::OPEN . '<style>' . $css . '</style>' . self::DRAWING . self::CLOSE);
            self::fail('an unsafe stylesheet was accepted');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('logo_svg_unsupported', $violation->rule);
            self::assertSame('logoFile', $violation->propertyPath);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nothingVisibleLeft(): iterable
    {
        yield 'empty'                       => [''];
        yield 'only definitions'            => ['<defs><linearGradient id="g"/></defs>'];
        yield 'shapes only in definitions'  => ['<defs><path id="p1" d="M0 0h10v10H0z"/></defs>'];
        yield 'artwork in a foreign object' => ['<foreignObject><div xmlns="http://www.w3.org/1999/xhtml">ACME</div></foreignObject>'];
        yield 'only a mask'                 => ['<mask id="m"><rect width="1" height="1"/></mask>'];
        yield 'only a symbol'               => ['<symbol id="s"><circle r="1"/></symbol>'];
        yield 'shape spelled in capitals'   => ['<PATH d="M0 0h10v10H0z"/>'];
        yield 'group spelled in capitals'   => ['<G><path d="M0 0h10v10H0z"/></G>'];
        yield 'shape inside a title'        => ['<title><rect width="1" height="1"/></title>'];
        yield 'shape inside a gradient'     => ['<linearGradient id="g"><rect width="1" height="1"/></linearGradient>'];
        yield 'empty text'                  => ['<text x="1" y="1"> </text>'];
        yield 'use of a missing element'    => ['<use href="#nothing"/>'];
        yield 'use of a gradient'           => ['<defs><linearGradient id="g"/></defs><use href="#g"/>'];
        yield 'use of a removed element'    => ['<foreignObject><path id="p" d="M0 0"/></foreignObject><use href="#p"/>'];
        yield 'image without data'          => ['<image width="1" height="1" href="data:image/png;base64, "/>'];
        yield 'use of an image without data' => ['<defs><image id="i" href="data:image/png;base64,"/></defs><use href="#i"/>'];
        yield 'use of empty text'           => ['<defs><text id="t"> </text></defs><use href="#t"/>'];
        yield 'use of a dangling use'       => ['<defs><use id="u" href="#nothing"/></defs><use href="#u"/>'];
        yield 'use of itself'               => ['<use id="u" href="#u"/>'];
        yield 'use of its own group'        => ['<g id="loop"><use href="#loop"/></g>'];
        yield 'use of a group with a clip path only' => ['<defs><g id="g"><clipPath id="c"><rect width="1" height="1"/></clipPath></g></defs><use href="#g"/>'];
        yield 'use of a symbol with nothing' => ['<symbol id="s"><title>x</title></symbol><use href="#s"/>'];
        yield 'chain of uses ending empty'  => ['<defs><g id="e"/><use id="u" href="#e"/></defs><use href="#u"/>'];
        yield 'use of a group with an empty use' => ['<defs><g id="e"/><g id="w"><use href="#e"/></g></defs><use href="#w"/>'];
        yield 'mutual cycle'                => ['<defs><g id="a"><use href="#b"/></g><g id="b"><use href="#a"/></g></defs><use href="#a"/>'];
        yield 'text only in a title'        => ['<text x="1" y="1"><title>Logo</title></text>'];
        yield 'text only in a style'        => ['<text x="1" y="1"><style>.a{fill:red}</style></text>'];
        yield 'text on a missing path'      => ['<text><textPath href="#missing">ACME</textPath></text>'];
        yield 'text on a gradient'          => ['<defs><linearGradient id="g"/></defs><text><textPath href="#g">ACME</textPath></text>'];
        yield 'text on its own path'        => ['<text><textPath id="t" href="#t">ACME</textPath></text>'];
        yield 'text on a path in a span'    => ['<defs><path id="c" d="M0 0h9"/></defs><text><tspan><a href="https://acme.example"><textPath href="#c">ACME</textPath></a></tspan></text>'];
        yield 'text on a basic shape'       => ['<defs><circle id="c" r="4"/></defs><text><textPath href="#c">ACME</textPath></text>'];
        yield 'text on a removed path'      => ['<foreignObject><path id="c" d="M0 0"/></foreignObject><text><textPath href="#c">ACME</textPath></text>'];
        yield 'symbol inside a used group'  => ['<defs><g id="x"><symbol><rect width="1" height="1"/></symbol></g></defs><use href="#x"/>'];
    }

    /**
     * Content that would be lost: an embedded or linked image, or a shape reused via <use>.
     *
     * @return iterable<string, array{string}>
     */
    public static function contentThatWouldBeLost(): iterable
    {
        yield 'image with external source'   => ['<image href="https://evil.example/x.png" width="1" height="1"/>'];
        yield 'image with a relative path'   => ['<defs><clipPath id="c"><path d="M0 0h10v10H0z"/></clipPath></defs><g clip-path="url(#c)"><image href="logo.png" width="10" height="10"/></g>'];
        yield 'image with an SVG data URL'   => ['<image href="data:image/svg+xml;base64,PHN2Zy8+" width="1" height="1"/>'];
        yield 'image with markup in its URL' => ['<image href="data:image/png;base64,AAAA&lt;script&gt;" width="1" height="1"/>'];
        yield 'image without href'           => ['<image width="1" height="1"/>'];
        yield 'use with external reference'  => ['<use href="https://evil.example/s.svg#a"/>'];
        yield 'text on an external path'     => ['<text><textPath href="https://evil.example/p.svg#c">ACME</textPath></text>'];
        yield 'text on a path without href'  => ['<text><textPath>ACME</textPath></text>'];
        yield 'text on a script path'        => ['<text><textPath href="javascript:alert(1)">ACME</textPath></text>'];
    }

    #[DataProvider('contentThatWouldBeLost')]
    public function testRejectsAFileThatWouldLoseContent(string $content): void
    {
        try {
            new SvgSanitizer()->sanitize(self::OPEN . $content . self::DRAWING . self::CLOSE);
            self::fail('content was dropped silently');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('logo_svg_unsupported', $violation->rule);
        }
    }

    public function testAnIdOfTheRootWinsOverALaterDuplicate(): void
    {
        $this->expectException(DomainRuleViolation::class);

        // The <use> refers to the root (a cycle), not to the path that has the same id
        new SvgSanitizer()->sanitize('<svg xmlns="http://www.w3.org/2000/svg" id="a"><defs><path id="a" d="M0 0h1v1H0z"/></defs><use href="#a"/></svg>');
    }

    #[DataProvider('nothingVisibleLeft')]
    public function testRejectsAFileWithNothingLeftToDraw(string $content): void
    {
        try {
            new SvgSanitizer()->sanitize(self::OPEN . $content . self::CLOSE);
            self::fail('an empty logo was accepted');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('logo_svg_unsupported', $violation->rule);
        }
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
            <!-- Generator: Adobe Illustrator 24.0.0, SVG Export Plug-In . SVG Version: 6.00 Build 0)  -->
            <!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd" [
                <!ENTITY ns_extend "http://ns.adobe.com/Extensibility/1.0/">
                <!ENTITY ns_ai "http://ns.adobe.com/AdobeIllustrator/10.0/">
                <!ENTITY ns_graphs "http://ns.adobe.com/Graphs/1.0/">
                <!ENTITY ns_vars "http://ns.adobe.com/Variables/1.0/">
                <!ENTITY ns_imrep "http://ns.adobe.com/ImageReplacement/1.0/">
                <!ENTITY ns_sfw "http://ns.adobe.com/SaveForWeb/1.0/">
                <!ENTITY ns_custom "http://ns.adobe.com/GenericCustomNamespace/1.0/">
                <!ENTITY ns_adobe_xpath "http://ns.adobe.com/XPath/1.0/">
                <!ENTITY ns_svg "http://www.w3.org/2000/svg">
                <!ENTITY ns_xlink "http://www.w3.org/1999/xlink">
                <!ENTITY red "#e30613">
            ]>
            <svg version="1.1" xmlns:x="&ns_extend;" xmlns:i="&ns_ai;" xmlns:graph="&ns_graphs;" xmlns="&ns_svg;"
                 xmlns:xlink="&ns_xlink;" x="0px" y="0px" viewBox="0 0 10 10" xml:space="preserve">
            <switch>
              <foreignObject requiredExtensions="&ns_ai;" x="0" y="0" width="1" height="1">
                <i:pgfRef xlink:href="#adobe_illustrator_pgf"/>
              </foreignObject>
              <g i:extraneous="self">
                <style type="text/css">.st0{fill:#1D1D1B;}</style>
                <rect width="10" height="10" fill="&red;"/>
                <text class="st0" x="1" y="9">A  B</text>
              </g>
            </switch>
            <i:pgf id="adobe_illustrator_pgf"><![CDATA[eJzLSM3JyQcABiwCFQ==]]></i:pgf>
            </svg>
            SVG;

        $clean = new SvgSanitizer()->sanitize($svg);

        foreach (['<switch>', '<g>', 'fill="#e30613"', '.st0{fill:#1D1D1B;}', '<text class="st0" x="1" y="9">A  B</text>', 'xml:space="preserve"'] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
        foreach (['&red;', 'DOCTYPE', 'foreignObject', 'pgf', 'eJzL', 'extraneous'] as $removed) {
            self::assertStringNotContainsString($removed, $clean);
        }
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
        yield 'predefined name, external' => ['<!ENTITY lt SYSTEM "file:///etc/passwd">'];
        yield 'predefined name, markup opening a comment' => ['<!ENTITY lt "x<!--"><!ENTITY c "red"><!-- -->'];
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

    /**
     * The DOCTYPE step reads bytes and does not see a DOCTYPE in UTF-16; it must not get through all the same.
     */
    public function testRejectsADoctypeInAnotherEncoding(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE svg [<!ATTLIST rect onload CDATA "alert(1)">]>'
            . self::OPEN . self::DRAWING . self::CLOSE;

        $this->expectException(DomainRuleViolation::class);

        new SvgSanitizer()->sanitize("\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', $svg));
    }

    public function testAnotherEncodingIsStoredAsUtf8(): void
    {
        $svg = '<?xml version="1.0" encoding="UTF-16"?>' . self::OPEN . '<text>Grüße</text>' . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize("\xFF\xFE" . iconv('UTF-8', 'UTF-16LE', $svg));

        self::assertStringStartsWith('<svg', $clean);
        self::assertStringContainsString('<text>Grüße</text>', $clean);
    }

    public function testKeepsReferencesBetweenGradientsAndPatterns(): void
    {
        // Inkscape: the stops live in one gradient, the gradient the shapes use refers to it
        $svg = self::OPEN . <<<'SVG'
              <defs>
                <linearGradient id="linearGradient1"><stop offset="0" style="stop-color:#e30613;stop-opacity:1"/></linearGradient>
                <linearGradient xlink:href="#linearGradient1" id="linearGradient2" x1="0" y1="0" x2="10" y2="0" gradientUnits="userSpaceOnUse"/>
                <radialGradient href="#linearGradient1" id="SVGID_1_"/>
                <pattern id="p2" href="#p1"/>
              </defs>
              <rect width="10" height="10" style="fill:url(#linearGradient2)"/>
            SVG . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize($svg);

        self::assertStringContainsString('<linearGradient xlink:href="#linearGradient1" id="linearGradient2"', $clean);
        self::assertStringContainsString('<radialGradient href="#linearGradient1" id="SVGID_1_"/>', $clean);
        self::assertStringContainsString('<pattern id="p2" href="#p1"/>', $clean);
        self::assertSame($clean, new SvgSanitizer()->sanitize($clean));
    }

    public function testHarmlessCssMentioningUrlsOrDataIsKept(): void
    {
        $css = '/* exported from https://example.com */ .metadata:hover{fill:#123456} .a{fill:url(\'#grad\')}';

        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<style>' . $css . '</style>' . self::DRAWING . self::CLOSE);

        self::assertStringContainsString('.metadata:hover{fill:#123456}', $clean);
        self::assertStringContainsString("url('#grad')", $clean);
    }

    public function testMismatchedQuotesInUrlAreNotAReference(): void
    {
        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<rect width="1" height="1" fill="url(\'&quot;#x\')"/>' . self::CLOSE);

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
            yield 'after ' . $name => [self::OPEN . $payload . self::DRAWING . self::CLOSE];
        }
        yield 'entities' => ['<!DOCTYPE svg [<!ENTITY c "#e30613">]>' . self::OPEN . '<rect width="1" height="1" fill="&c;"/><text>&amp; &lt;b&gt;</text>' . self::CLOSE];
        yield 'style with comment and quotes' => [self::OPEN . '<style>/* https://example.com */ .a{fill:url("#g")}</style>' . self::DRAWING . self::CLOSE];
        yield 'CDATA text' => [self::OPEN . '<text><![CDATA[a < b & c]]></text>' . self::CLOSE];
        yield 'text on a path' => [self::OPEN . '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/></defs><text><textPath xlink:href="#c" startOffset="50%"><a href="https://acme.example">ACME</a></textPath></text>' . self::CLOSE];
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
        $css = 'rect{font-family:"//evil.example"}' . str_repeat('/* a ', 300000);

        $this->expectException(DomainRuleViolation::class);

        new SvgSanitizer()->sanitize(self::OPEN . '<style>' . $css . '</style>' . self::DRAWING . self::CLOSE);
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

    public function testKeepsReferencesAndEmbeddedRasterImagesOfCommonExports(): void
    {
        $png = 'data:image/png;base64,iVBORw0KGgo' . "\n" . str_repeat('AAAA', 250_000);
        $svg = self::OPEN . <<<SVG
              <defs>
                <rect id="SVGID_1_" width="10" height="10"/>
                <path id="path-1" d="M0 0h5v5H0z"/>
                <image id="_Image1" width="10" height="10" xlink:href="{$png}"/>
                <pattern id="pattern0" patternContentUnits="objectBoundingBox" width="1" height="1"><use xlink:href="#_Image1"/></pattern>
              </defs>
              <clipPath id="SVGID_2_"><use xlink:href="#SVGID_1_" style="overflow:visible;"/></clipPath>
              <path style="clip-path:url(#SVGID_2_)" d="M0 0h10v10H0z"/>
              <use fill="#e30613" xlink:href="#path-1"/>
              <rect width="10" height="10" fill="url(#pattern0)"/>
              <use xlink:href="#_Image1" x="2"/>
              <a href="https://example.com" transform="translate(1 1)"><circle r="1"/></a>
            SVG . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize($svg);

        foreach ([
            '<clipPath id="SVGID_2_"><use xlink:href="#SVGID_1_" style="overflow:visible;"/></clipPath>',
            '<use fill="#e30613" xlink:href="#path-1"/>',
            '<pattern id="pattern0" patternContentUnits="objectBoundingBox" width="1" height="1"><use xlink:href="#_Image1"/></pattern>',
            'xlink:href="data:image/png;base64,iVBORw0KGgo',
            '<use xlink:href="#_Image1" x="2"/>',
            '<g transform="translate(1 1)"><circle r="1"/></g>',
        ] as $kept) {
            self::assertStringContainsString($kept, $clean);
        }
        self::assertStringNotContainsString('example.com', $clean);
        self::assertSame($clean, new SvgSanitizer()->sanitize($clean));
    }

    public function testKeepsTextOnAPath(): void
    {
        $svg = self::OPEN . '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/></defs><circle r="1"/>'
            . '<text><textPath xlink:href="#c" startOffset="50%" text-anchor="middle">ACME</textPath></text>' . self::CLOSE;

        $clean = new SvgSanitizer()->sanitize($svg);

        self::assertStringContainsString('<textPath xlink:href="#c" startOffset="50%" text-anchor="middle">ACME</textPath>', $clean);
    }

    public function testLinkInsideTextBecomesATextSpan(): void
    {
        $sanitizer = new SvgSanitizer();

        // A text span keeps the link's styling
        $clean = $sanitizer->sanitize(self::OPEN . '<text x="1" y="9">Visit <a href="https://acme.example" fill="red" class="k" style="font-weight:bold"><tspan>acme</tspan> now</a></text>' . self::CLOSE);
        self::assertStringContainsString('<text x="1" y="9">Visit <tspan fill="red" class="k" style="font-weight:bold"><tspan>acme</tspan> now</tspan></text>', $clean);

        // Inside text on a path, and around it
        $path  = '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/></defs><circle r="1"/>';
        $clean = $sanitizer->sanitize(self::OPEN . $path . '<text><textPath href="#c"><a href="https://acme.example">ACME</a></textPath></text>' . self::CLOSE);
        self::assertStringContainsString('<text><textPath href="#c"><tspan>ACME</tspan></textPath></text>', $clean);
        $clean = $sanitizer->sanitize(self::OPEN . $path . '<text><a href="https://acme.example"><textPath href="#c">ACME</textPath></a></text>' . self::CLOSE);
        self::assertStringContainsString('<text><textPath href="#c">ACME</textPath></text>', $clean);
        self::assertStringNotContainsString('acme.example', $clean);

        // Around text on a path, the content takes the link's styling along (but not its id, which stays unique)
        $clean = $sanitizer->sanitize(self::OPEN . $path . '<text><a id="l" href="https://acme.example" fill="#e30613" style="font-weight:bold">Hello <textPath href="#c" fill="#000">ACME</textPath></a></text>' . self::CLOSE);
        self::assertStringContainsString('<text><tspan fill="#e30613" style="font-weight:bold">Hello </tspan><textPath href="#c" fill="#000" style="font-weight:bold">ACME</textPath></text>', $clean);
        self::assertStringNotContainsString('id="l"', $clean);

        // Also through nested links, which leaves the text on the path drawn
        $clean = $sanitizer->sanitize(self::OPEN . '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/></defs><text><a fill="red"><a><textPath href="#c">ACME</textPath></a></a></text>' . self::CLOSE);
        self::assertStringContainsString('<text><textPath href="#c" fill="red">ACME</textPath></text>', $clean);

        // The link's own target never becomes the path of the text
        $clean = $sanitizer->sanitize(self::OPEN . '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/><path id="other" d="M0 0h9"/></defs><text><a href="#other"><textPath xlink:href="#c">ACME</textPath></a></text>' . self::CLOSE);
        self::assertStringContainsString('<text><textPath xlink:href="#c">ACME</textPath></text>', $clean);

        // Spaces kept by the link stay kept
        $clean = $sanitizer->sanitize(self::OPEN . '<text xml:space="default"><a xml:space="preserve">  a   b </a></text>' . self::CLOSE);
        self::assertStringContainsString('<tspan xml:space="preserve">  a   b </tspan>', $clean);
    }

    public function testEveryAttributeOfTheRootIsChecked(): void
    {
        $clean = new SvgSanitizer()->sanitize('<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="urn:x" onload="alert(document.cookie)" x:onload="">' . self::DRAWING . self::CLOSE);

        self::assertStringNotContainsString('alert', $clean);
        self::assertSame($clean, new SvgSanitizer()->sanitize($clean));
    }

    public function testAnImageKeepsOnlyItsEmbeddedData(): void
    {
        $clean = new SvgSanitizer()->sanitize(self::OPEN . '<image width="1" height="1" href="data:image/png;base64,iVBORw0KGgo=" xlink:href="https://evil.example/x.png"/>' . self::CLOSE);

        self::assertStringContainsString('href="data:image/png;base64,iVBORw0KGgo="', $clean);
        self::assertStringNotContainsString('evil.example', $clean);
    }

    /**
     * Crafted files must not make the cleaning itself slow (it runs within the request's time limit).
     *
     * @return iterable<string, array{string, bool}>
     */
    public static function largeDocuments(): iterable
    {
        yield 'many references' => [self::OPEN . '<defs><path id="a" d="M0 0h1v1H0z"/></defs>' . str_repeat('<use href="#a"/>', 20_000) . self::CLOSE, true];

        // Nested targets, each referenced once, around a large body that draws nothing: nothing returns early
        $levels = 250;
        $head   = '';
        $uses   = '';
        for ($i = 0; $i < $levels; ++$i) {
            $head .= '<g id="g' . $i . '">';
            $uses .= '<use href="#g' . $i . '"/>';
        }
        yield 'nested references' => [self::OPEN . '<defs>' . $head . str_repeat('<g/>', 49_000) . str_repeat('</g>', $levels) . '</defs>' . $uses . self::CLOSE, false];
    }

    public function testRejectsFilesWithTooManyElements(): void
    {
        try {
            new SvgSanitizer()->sanitize(self::OPEN . str_repeat('<g/>', 50_000) . self::DRAWING . self::CLOSE);
            self::fail('a file with too many elements was accepted');
        } catch (DomainRuleViolation $violation) {
            self::assertSame('logo_svg_unsupported', $violation->rule);
        }
    }

    #[DataProvider('largeDocuments')]
    public function testLargeDocumentsAreCheckedQuickly(string $svg, bool $accepted): void
    {
        // Below the element cap, so the checks after parsing really run
        self::assertLessThan(50_000, substr_count($svg, '<'));
        $start = microtime(true);

        try {
            new SvgSanitizer()->sanitize($svg);
            self::assertTrue($accepted, 'accepted');
        } catch (DomainRuleViolation $violation) {
            self::assertFalse($accepted, 'rejected');
            self::assertSame('logo_svg_unsupported', $violation->rule);
        }

        self::assertLessThan(5.0, microtime(true) - $start);
    }

    public function testShapesInGroupsSwitchesNestedSvgAndTextAreDrawn(): void
    {
        $sanitizer = new SvgSanitizer();

        foreach ([
            '<g><g><path d="M0 0h10v10H0z"/></g></g>',
            '<switch><g><circle r="1"/></g></switch>',
            '<svg viewBox="0 0 1 1"><rect width="1" height="1"/></svg>',
            '<text x="1" y="1"><tspan>ACME</tspan></text>',
            '<defs><path id="unused" d="M0 0"/></defs><ellipse rx="1" ry="1"/>',
            '<defs><path id="p" d="M0 0"/></defs><use href="#p"/>',
            '<defs><path id="p" d="M0 0"/></defs><use id="u1" href="#p"/><use href="#u1" x="2"/>',
            '<symbol id="Sym"><clipPath id="c"><use xlink:href="#r"/></clipPath><rect id="r" width="1" height="1" clip-path="url(#c)"/></symbol><use xlink:href="#Sym"/>',
            '<image width="1" height="1" href="data:image/jpg;charset=utf-8;base64,/9j/4A=="/>',
            '<image width="1" height="1" href="DATA:IMAGE/PNG;BASE64,iVBORw0KGgo="/>',
            '<image width="1" height="1" href="data:image/webp;base64,UklGRg=="/>',
            '<a href="https://example.com"><rect width="1" height="1"/></a>',
            '<defs><symbol id="s"><path d="M0 0h1v1H0z"/></symbol></defs><use href="#s"/>',
            '<defs><path id="c" d="M1 5a4 4 0 1 1 8 0"/></defs><text><textPath href="#c" startOffset="50%">ACME</textPath></text>',
        ] as $content) {
            self::assertStringStartsWith('<svg', $sanitizer->sanitize(self::OPEN . $content . self::CLOSE));
        }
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
