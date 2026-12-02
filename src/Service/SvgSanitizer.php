<?php

namespace App\Service;

use DOMAttr;
use DOMDocument;
use DOMElement;

/**
 * Cleans an uploaded SVG logo with an allow-list: only drawing elements and presentation attributes survive.
 * Everything that can run script, load other resources or link somewhere is removed — scripts, foreignObject,
 * images, links, animations (they can set href at runtime), href/xlink:href, event handlers, external url(),
 * comments and processing instructions. A DOCTYPE is removed before parsing (see expandInternalEntities()).
 *
 * The logo is shown via <img>, where browsers never run scripts; the cleaning matters when the file is opened
 * directly from /uploads, which shares the app's origin.
 */
final class SvgSanitizer
{
    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    /** Upper limit for a document after entity expansion (the upload itself is limited to 4 MB) */
    private const int MAX_EXPANDED_BYTES = 8 * 1024 * 1024;

    /** Local names, compared lower-case */
    private const array ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan',
        'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern',
        'filter', 'feblend', 'fecolormatrix', 'fecomposite', 'fedropshadow', 'feflood', 'fegaussianblur',
        'femerge', 'femergenode', 'femorphology', 'feoffset',
    ];

    /** Local names without namespace, compared lower-case */
    private const array ATTRIBUTES = [
        'id', 'class', 'style', 'version', 'viewbox', 'preserveaspectratio', 'width', 'height',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'fx', 'fy', 'fr', 'd', 'points', 'transform',
        'fill', 'fill-opacity', 'fill-rule', 'clip-rule', 'stroke', 'stroke-width', 'stroke-linecap',
        'stroke-linejoin', 'stroke-miterlimit', 'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity',
        'opacity', 'color', 'display', 'visibility', 'overflow', 'offset', 'stop-color', 'stop-opacity',
        'gradientunits', 'gradienttransform', 'spreadmethod', 'patternunits', 'patterncontentunits',
        'patterntransform', 'clip-path', 'clippathunits', 'mask', 'maskunits', 'maskcontentunits',
        'filter', 'filterunits', 'primitiveunits', 'in', 'in2', 'result', 'stddeviation', 'dx', 'dy', 'mode', 'type',
        'values', 'operator', 'k1', 'k2', 'k3', 'k4', 'flood-color', 'flood-opacity', 'radius',
        'color-interpolation-filters', 'font-family', 'font-size', 'font-weight', 'font-style', 'text-anchor',
        'dominant-baseline', 'letter-spacing', 'word-spacing', 'text-decoration', 'shape-rendering',
        'vector-effect', 'paint-order', 'mix-blend-mode', 'isolation',
    ];

    /**
     * @throws DomainRuleViolation when the content is not an SVG document
     */
    public function sanitize(string $svg): string
    {
        if (trim($svg) === '') {
            throw self::notAnSvg();
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Entities are expanded beforehand (internal text entities only), never by libxml: no LIBXML_NOENT, no network
        $loaded = $dom->loadXML(self::expandInternalEntities($svg), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->documentElement;
        if (!$loaded || !$root instanceof DOMElement || $root->namespaceURI !== self::SVG_NAMESPACE || strtolower($root->localName) !== 'svg') {
            throw self::notAnSvg();
        }
        // The DOCTYPE was removed before parsing; one that is still there was hidden from that step (e.g. behind a
        // "<!DOCTYPE" inside a comment) and would reach libxml unchecked
        if ($dom->doctype !== null) {
            throw self::notAnSvg();
        }

        // Comments and processing instructions (e.g. xml-stylesheet) next to the root
        foreach (iterator_to_array($dom->childNodes) as $node) {
            if ($node !== $root) {
                $dom->removeChild($node);
            }
        }

        $this->clean($root);
        $clean = (string) $dom->saveXML($root);

        // Never store a file that is no longer well-formed (it would show as a broken image)
        $check = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $valid = $check->loadXML($clean, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$valid) {
            throw self::notAnSvg();
        }

        return $clean;
    }

    /**
     * Illustrator exports declare e.g. <!ENTITY ns_svg "http://www.w3.org/2000/svg"> and use xmlns="&ns_svg;". The
     * DOCTYPE is removed and simple internal text entities are replaced in the text. The internal subset may contain
     * only comments and such entities (the first declaration of a name counts; declarations of the predefined entities
     * are ignored); anything else — external or parameter entities, markup in values, other declarations — is
     * rejected, as is any further "<!DOCTYPE" in the file. An external DTD reference is just removed.
     */
    private static function expandInternalEntities(string $svg): string
    {
        if (!preg_match('/<!DOCTYPE\b[^\[>]*(?:\[(.*?)\])?\s*>/is', $svg, $doctype, PREG_OFFSET_CAPTURE)) {
            return $svg;
        }

        // One pass from left to right over comments, declarations of the predefined entities (XML allows them, e.g.
        // <!ENTITY lt "&#38;#60;">; they keep their meaning and are ignored) and simple text entities. A commented-out
        // declaration is never used. Values cannot contain "<", so a valid declaration never contains "<!--"; one broken
        // by it leaves its "<!ENTITY" text behind, and anything left over rejects the document.
        $entities = [];
        $rest     = preg_replace_callback(
            '/<!--.*?-->|<!ENTITY\s+(?:lt|gt|amp|quot|apos)\s+(?:"[^"<]*"|\'[^\'<]*\')\s*>|<!ENTITY\s+([A-Za-z_][\w.-]*)\s+(["\'])([^"\'&%<]*)\2\s*>/s',
            static function (array $m) use (&$entities): string {
                $name = $m[1] ?? '';
                // Comments and predefined entities: nothing to keep
                if ($name === '') {
                    return '';
                }
                // For a repeated declaration the first one counts, as in XML
                $entities[$name] ??= $m[3];

                return '';
            },
            $doctype[1][0] ?? '',
        );
        if ($rest === null || trim($rest) !== '') {
            throw self::notAnSvg();
        }

        $body = substr($svg, 0, $doctype[0][1]) . substr($svg, $doctype[0][1] + strlen($doctype[0][0]));
        // Any further "<!DOCTYPE" (a second one, or text in a comment or CDATA) is rejected: it could hide the real
        // DOCTYPE from this step, and the output would no longer clean to itself
        if (stripos($body, '<!DOCTYPE') !== false) {
            throw self::notAnSvg();
        }
        foreach ($entities as $name => $value) {
            $replacement = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);
            // A long value referenced many times would grow the document quadratically: refuse before building it
            $grown = strlen($body) + substr_count($body, '&' . $name . ';') * strlen($replacement);
            if ($grown > self::MAX_EXPANDED_BYTES) {
                throw self::notAnSvg();
            }
            $body = str_replace('&' . $name . ';', $replacement, $body);
        }

        return $body;
    }

    private static function notAnSvg(): DomainRuleViolation
    {
        return new DomainRuleViolation('logo_unreadable', 'settings.logo.unreadable', propertyPath: 'logoFile');
    }

    private function clean(DOMElement $element): void
    {
        foreach (iterator_to_array($element->attributes) as $attribute) {
            /** @var DOMAttr $attribute */
            if (!$this->isAllowedAttribute($attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }

        if (strtolower($element->localName) === 'style') {
            $this->cleanStyle($element);

            return;
        }

        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if ($this->isAllowedElement($child)) {
                    $this->clean($child);
                } else {
                    $element->removeChild($child);
                }
            } elseif ($child->nodeType !== XML_TEXT_NODE && $child->nodeType !== XML_CDATA_SECTION_NODE) {
                // Comments, processing instructions, entity references
                $element->removeChild($child);
            }
        }
    }

    /**
     * The browser joins all text of a <style> element into one stylesheet, so a comment or CDATA section in the middle
     * of "url(" must not split it into harmless-looking parts: the joined text is checked, and it replaces the children.
     */
    private function cleanStyle(DOMElement $style): void
    {
        $css = '';
        foreach (iterator_to_array($style->childNodes) as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $css .= $child->nodeValue;
            }
            $style->removeChild($child);
        }

        if ($css !== '' && self::isSafeValue($css)) {
            $style->appendChild($style->ownerDocument->createTextNode($css));
        }
    }

    private function isAllowedElement(DOMElement $element): bool
    {
        return $element->namespaceURI === self::SVG_NAMESPACE
            && in_array(strtolower($element->localName), self::ELEMENTS, true);
    }

    private function isAllowedAttribute(DOMAttr $attribute): bool
    {
        // Attributes in another namespace (xlink:href, xml:base, ...) are never needed for a logo
        if ($attribute->namespaceURI !== null) {
            return false;
        }

        return in_array(strtolower($attribute->localName), self::ATTRIBUTES, true)
            && self::isSafeValue($attribute->value);
    }

    /**
     * Rejects script URLs, data URLs and every url() that is not a reference into the document (url(#id)), also when
     * hidden with whitespace, control characters or CSS escapes.
     */
    private static function isSafeValue(string $value): bool
    {
        // A failing regular expression (e.g. backtrack limit on huge input) returns null: treat that as unsafe
        $normalize  = static fn(string $text): ?string => ($n = preg_replace('/[\x00-\x20\x7f]+/', '', $text)) === null ? null : strtolower($n);
        $normalized = $normalize($value);
        if ($normalized === null || str_contains($normalized, '\\')) {
            return false;
        }

        // Functions that load something from a plain string (url() is handled below; data: URLs need one of these)
        foreach (['javascript:', 'vbscript:', 'expression(', '@import', 'behavior:', '-moz-binding', 'image-set(', 'image(', 'cross-fade(', 'element(', 'src('] as $needle) {
            if (str_contains($normalized, $needle)) {
                return false;
            }
        }

        // "//" catches absolute and protocol-relative URLs. Only this check ignores CSS comments ("/* see https://… */"),
        // because stripping comments could also hide a url() behind a "/*" inside a CSS string from the checks above.
        $withoutComments = preg_replace('#/\*.*?\*/#s', '', $value);
        $uncommented     = $withoutComments === null ? null : $normalize($withoutComments);
        if ($uncommented === null || str_contains($uncommented, '//')) {
            return false;
        }

        // Every url( must be a complete reference into the document: url(#id), url('#id') or url("#id")
        $references = preg_match_all('/url\((["\']?)#[^"\'()]*\1\)/', $normalized);

        return $references !== false && substr_count($normalized, 'url(') === $references;
    }
}
