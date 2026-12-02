<?php

namespace App\Service;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Cleans an uploaded SVG logo with an allow-list: only drawing elements and presentation attributes survive.
 * Everything that can run script, load other resources or link somewhere is removed — scripts, foreignObject,
 * animations (they can set href at runtime), event handlers, external url(), comments and processing instructions;
 * links keep their content and attributes (as a group, inside text as a text span). href/xlink:href is only kept as a
 * reference into the document ("#id" on gradients, patterns, <use> and <textPath>) or as an embedded raster image
 * (data:image/png|jpeg|gif|webp on <image>). A DOCTYPE is removed before parsing (see expandInternalEntities()). A file
 * that would lose part of its picture (an <image>, <use> or <textPath> that points elsewhere, an unsafe stylesheet) or
 * that has nothing to draw left is rejected instead of being stored incomplete. Content inside a removed foreignObject
 * (e.g. the private data of Illustrator exports) is dropped without a check.
 *
 * A file with more than MAX_ELEMENTS elements is rejected, and the checks after parsing are linear. Not limited: how
 * long libxml needs to parse a pathological file (e.g. hundreds of thousands of attributes on one element) and how much
 * work the browser has to do to draw the file (references via <use>, masks, clip paths or patterns can multiply each
 * other). Only admins can upload a logo.
 *
 * The logo is shown via <img>, where browsers never run scripts; the cleaning matters when the file is opened
 * directly from /uploads, which shares the app's origin.
 */
final class SvgSanitizer
{
    private const string SVG_NAMESPACE   = 'http://www.w3.org/2000/svg';
    private const string XLINK_NAMESPACE = 'http://www.w3.org/1999/xlink';
    private const string XML_NAMESPACE   = 'http://www.w3.org/XML/1998/namespace';

    /** Upper limit for a document after entity expansion (the upload itself is limited to 4 MB) */
    private const int MAX_EXPANDED_BYTES = 8 * 1024 * 1024;

    /** Far more elements than a logo needs; keeps the time and memory of the cleaning bounded */
    private const int MAX_ELEMENTS = 50_000;

    /** Local names, compared lower-case */
    private const array ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'switch', 'use', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'tspan', 'textpath', 'image',
        'lineargradient', 'radialgradient', 'stop', 'clippath', 'mask', 'pattern',
        'filter', 'feblend', 'fecolormatrix', 'fecomposite', 'fedropshadow', 'feflood', 'fegaussianblur',
        'femerge', 'femergenode', 'femorphology', 'feoffset',
    ];

    /** Elements that draw something (exact names, browsers ignore other spellings): a logo without any is empty */
    private const array DRAWING_ELEMENTS = ['path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon', 'text', 'use', 'image'];

    /** Containers that draw their content (anything else, e.g. defs, clipPath or pattern, is only referenced) */
    private const array DRAWING_CONTAINERS = ['svg', 'g', 'switch'];

    /** Elements that are nothing without their href: one whose href was removed would leave a gap in the picture */
    private const array CONTENT_ELEMENTS = ['image', 'use', 'textPath'];

    /**
     * Elements that may refer to another one via href="#id" (Inkscape gradients, Illustrator clip groups, Sketch, text
     * on a curve)
     */
    private const array REFERENCING_ELEMENTS = ['lineargradient', 'radialgradient', 'pattern', 'use', 'textpath'];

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
        'startoffset', 'method', 'spacing', 'side', 'textlength', 'lengthadjust',
    ];

    /**
     * @throws DomainRuleViolation when the content is not an SVG document, or cannot be stored safely and completely
     */
    public function sanitize(string $svg): string
    {
        if (trim($svg) === '') {
            throw LogoViolation::unreadable();
        }

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // Entities are expanded beforehand (internal text entities only), never by libxml: no LIBXML_NOENT, no network
        $loaded = $dom->loadXML(self::expandInternalEntities($svg), LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->documentElement;
        if (!$loaded || !$root instanceof DOMElement || $root->namespaceURI !== self::SVG_NAMESPACE || strtolower($root->localName) !== 'svg') {
            throw LogoViolation::unreadable();
        }
        // The DOCTYPE was removed before parsing; one that is still there was hidden from that step (e.g. behind a
        // "<!DOCTYPE" inside a comment) and would reach libxml unchecked
        if ($dom->doctype !== null) {
            throw LogoViolation::unreadable();
        }
        if ($dom->getElementsByTagName('*')->length > self::MAX_ELEMENTS) {
            throw LogoViolation::unsupportedSvg();
        }

        // Comments and processing instructions (e.g. xml-stylesheet) next to the root
        foreach (iterator_to_array($dom->childNodes, false) as $node) {
            if ($node !== $root) {
                $dom->removeChild($node);
            }
        }

        $this->clean($root);
        if (!self::drawsSomething($root)) {
            throw LogoViolation::unsupportedSvg();
        }
        $clean = (string) $dom->saveXML($root);

        // Never store a file that is no longer well-formed (it would show as a broken image)
        $check = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $valid = $check->loadXML($clean, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$valid) {
            throw LogoViolation::unreadable();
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
        // declaration is never used. This step accepts no "<" in values (XML would allow markup there), so a valid
        // declaration never contains "<!--"; one broken by it leaves its "<!ENTITY" text behind, and anything left over
        // rejects the document.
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
            throw LogoViolation::unreadable();
        }

        $body = substr($svg, 0, $doctype[0][1]) . substr($svg, $doctype[0][1] + strlen($doctype[0][0]));
        // Any further "<!DOCTYPE" (a second one, or text in a comment or CDATA) is rejected: it could hide the real
        // DOCTYPE from this step, and the output would no longer clean to itself
        if (stripos($body, '<!DOCTYPE') !== false) {
            throw LogoViolation::unreadable();
        }
        foreach ($entities as $name => $value) {
            $replacement = htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);
            // A long value referenced many times would grow the document quadratically: refuse before building it
            $grown = strlen($body) + substr_count($body, '&' . $name . ';') * strlen($replacement);
            if ($grown > self::MAX_EXPANDED_BYTES) {
                throw LogoViolation::unreadable();
            }
            $body = str_replace('&' . $name . ';', $replacement, $body);
        }

        return $body;
    }

    /**
     * Whether anything is drawn: a shape, text with content, an embedded image with data, or a <use> of an element that
     * draws something (followed through chains; a cycle draws nothing). It only counts when every element above it
     * draws its content (shapes in definitions, clip paths, masks or patterns are only referenced). The work is linear
     * in the size of the document (times the nesting depth, which libxml limits).
     */
    private static function drawsSomething(DOMElement $root): bool
    {
        $elements = [$root, ...iterator_to_array($root->getElementsByTagNameNS(self::SVG_NAMESPACE, '*'), false)];
        $ids      = [];
        foreach ($elements as $element) {
            $id = $element->getAttribute('id');
            // The first element with an id counts, as in browsers
            if ($id !== '') {
                $ids[$id] ??= $element;
            }
        }

        // Bottom-up: text content (character data and text spans only, e.g. not <title> or <style>) and what draws by
        // itself
        $hasText = [];
        $queue   = [];
        foreach (array_reverse($elements) as $element) {
            $text = false;
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement && !$text) {
                    // Only text spans are drawn inside text (not e.g. the content of <style> or <title>); text on a
                    // path only directly in <text> and along an existing <path> (browsers differ for basic shapes)
                    $text = match ($child->localName) {
                        'tspan'    => $hasText[spl_object_id($child)],
                        'textPath' => $hasText[spl_object_id($child)] && $element->localName === 'text'
                            && self::target($child, $ids)?->localName === 'path',
                        default    => false,
                    };
                } elseif (!$text && ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE)) {
                    $text = trim($child->nodeValue) !== '';
                }
            }
            $hasText[spl_object_id($element)] = $text;
            $drawsByItself = match ($element->localName) {
                'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon' => true,
                'text'  => $text,
                'image' => self::hasImageData($element),
                default => false,
            };
            if ($drawsByItself) {
                $queue[] = $element;
            }
        }

        $referrers = [];
        foreach ($elements as $element) {
            if ($element->localName === 'use' && ($target = self::target($element, $ids)) !== null) {
                $referrers[spl_object_id($target)][] = $element;
            }
        }

        // What draws something makes its container draw (a symbol through a <use>) and every <use> of it
        $draws = [];
        while (($element = array_pop($queue)) !== null) {
            $key = spl_object_id($element);
            if (isset($draws[$key])) {
                continue;
            }
            $draws[$key] = true;
            $parent      = $element->parentNode;
            // A symbol is only drawn by a <use> of it, never as part of its parent
            if ($element->localName !== 'symbol' && $parent instanceof DOMElement
                && in_array($parent->localName, [...self::DRAWING_CONTAINERS, 'symbol'], true)) {
                $queue[] = $parent;
            }
            array_push($queue, ...$referrers[$key] ?? []);
        }

        // Top-down: an element is shown when everything above it draws its content
        $shown = [spl_object_id($root) => true];
        foreach (array_slice($elements, 1) as $element) {
            $parent  = $element->parentNode;
            $isShown = ($shown[spl_object_id($parent)] ?? false) && in_array($parent->localName, self::DRAWING_CONTAINERS, true);
            $shown[spl_object_id($element)] = $isShown;
            if ($isShown && in_array($element->localName, self::DRAWING_ELEMENTS, true) && isset($draws[spl_object_id($element)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The element a <use> or <textPath> refers to, or null when it is missing or contains the referrer itself (a cycle
     * draws nothing).
     *
     * @param array<string, DOMElement> $ids
     */
    private static function target(DOMElement $referrer, array $ids): ?DOMElement
    {
        $target = $ids[substr(self::href($referrer), 1)] ?? null;

        return $target === null || $target->contains($referrer) ? null : $target;
    }

    private static function hasImageData(DOMElement $image): bool
    {
        $data = strstr(self::href($image), ',');

        return $data !== false && preg_replace('/\s+/', '', substr($data, 1)) !== '';
    }

    /** href wins over xlink:href, as in browsers */
    private static function href(DOMElement $element): string
    {
        return $element->getAttribute('href') ?: $element->getAttributeNS(self::XLINK_NAMESPACE, 'href');
    }

    private function clean(DOMElement $element): void
    {
        // A list, not the attribute map: its keys are local names, so "onload" and "x:onload" would share one entry
        // and only one of them would be checked
        foreach (iterator_to_array($element->attributes, false) as $attribute) {
            /** @var DOMAttr $attribute */
            if (!$this->isAllowedAttribute($attribute)) {
                $element->removeAttributeNode($attribute);
            }
        }

        // An <image>, <use> or <textPath> whose href pointed elsewhere would leave a gap in the picture
        if (in_array($element->localName, self::CONTENT_ELEMENTS, true)
            && !$element->hasAttribute('href') && !$element->hasAttributeNS(self::XLINK_NAMESPACE, 'href')) {
            throw LogoViolation::unsupportedSvg();
        }

        if (strtolower($element->localName) === 'style') {
            $this->cleanStyle($element);

            return;
        }

        foreach (iterator_to_array($element->childNodes, false) as $child) {
            $this->cleanChild($element, $child);
        }
    }

    private function cleanChild(DOMElement $parent, DOMNode $child): void
    {
        if ($child instanceof DOMElement) {
            if ($this->isAllowedElement($child)) {
                $this->clean($child);
            } elseif ($child->namespaceURI === self::SVG_NAMESPACE && strtolower($child->localName) === 'a') {
                $this->unwrapLink($parent, $child);
            } else {
                $parent->removeChild($child);
            }
        } elseif ($child->nodeType !== XML_TEXT_NODE && $child->nodeType !== XML_CDATA_SECTION_NODE) {
            // Comments, processing instructions, entity references
            $parent->removeChild($child);
        }
    }

    /**
     * Keeps the content of a link without the link (its target is dropped with the attributes that clean() does not
     * allow): a group with the link's attributes (e.g. a transform), inside text a text span (e.g. its colour). Around a
     * <textPath>, which a text span cannot hold, the content moves up and takes the link's attributes along.
     */
    private function unwrapLink(DOMElement $parent, DOMElement $link): void
    {
        $document = $link->ownerDocument;
        $inText   = in_array($parent->localName, ['text', 'tspan', 'textPath'], true);
        if (!$inText || $link->getElementsByTagNameNS(self::SVG_NAMESPACE, 'textPath')->length === 0) {
            $group = $document->createElementNS(self::SVG_NAMESPACE, $inText ? 'tspan' : 'g');
            self::copyLinkAttributes($link, $group, withId: true);
            while ($link->firstChild !== null) {
                $group->appendChild($link->firstChild);
            }
            $parent->replaceChild($group, $link);
            $this->clean($group);

            return;
        }

        $content = [];
        foreach (iterator_to_array($link->childNodes, false) as $node) {
            if ($node instanceof DOMElement) {
                self::copyLinkAttributes($link, $node, withId: false);
            } elseif (($node->nodeType === XML_TEXT_NODE || $node->nodeType === XML_CDATA_SECTION_NODE) && trim($node->nodeValue) !== '') {
                $span = $document->createElementNS(self::SVG_NAMESPACE, 'tspan');
                self::copyLinkAttributes($link, $span, withId: false);
                $span->appendChild($node);
                $node = $span;
            }
            $parent->insertBefore($node, $link);
            $content[] = $node;
        }
        $parent->removeChild($link);
        foreach ($content as $node) {
            $this->cleanChild($parent, $node);
        }
    }

    /**
     * Copies the link's attributes without a namespace and xml:space where the element has none of its own (clean()
     * checks them afterwards). The id only when the link is replaced by one element, so that ids stay unique.
     */
    private static function copyLinkAttributes(DOMElement $link, DOMElement $to, bool $withId): void
    {
        foreach (iterator_to_array($link->attributes, false) as $attribute) {
            /** @var DOMAttr $attribute */
            // Never the link target: on a <textPath> an href="#id" would move the text to another path
            if ($attribute->namespaceURI === null && $attribute->name !== 'href' && ($withId || $attribute->name !== 'id')
                && !$to->hasAttribute($attribute->name)) {
                $to->setAttribute($attribute->name, $attribute->value);
            } elseif ($attribute->namespaceURI === self::XML_NAMESPACE && $attribute->localName === 'space'
                && !$to->hasAttributeNS(self::XML_NAMESPACE, 'space')) {
                $to->setAttributeNS(self::XML_NAMESPACE, 'xml:space', $attribute->value);
            }
        }
    }

    /**
     * The browser joins all text of a <style> element into one stylesheet, so a comment or CDATA section in the middle
     * of "url(" must not split it into harmless-looking parts: the joined text is checked, and it replaces the children.
     * An unsafe stylesheet (e.g. an embedded font) rejects the file: dropping it would silently change all its colours.
     */
    private function cleanStyle(DOMElement $style): void
    {
        $css = '';
        foreach (iterator_to_array($style->childNodes, false) as $child) {
            if ($child->nodeType === XML_TEXT_NODE || $child->nodeType === XML_CDATA_SECTION_NODE) {
                $css .= $child->nodeValue;
            }
            $style->removeChild($child);
        }

        if ($css === '') {
            return;
        }
        if (!self::isSafeValue($css)) {
            throw LogoViolation::unsupportedSvg();
        }
        $style->appendChild($style->ownerDocument->createTextNode($css));
    }

    private function isAllowedElement(DOMElement $element): bool
    {
        return $element->namespaceURI === self::SVG_NAMESPACE
            && in_array(strtolower($element->localName), self::ELEMENTS, true);
    }

    private function isAllowedAttribute(DOMAttr $attribute): bool
    {
        $name = strtolower($attribute->localName);

        if ($name === 'href' && ($attribute->namespaceURI === null || $attribute->namespaceURI === self::XLINK_NAMESPACE)) {
            $element = strtolower($attribute->ownerElement->localName);

            // A reference into the document cannot load anything
            if (in_array($element, self::REFERENCING_ELEMENTS, true)) {
                return preg_match('/^#[A-Za-z_][\w.:-]*$/D', $attribute->value) === 1;
            }

            // An embedded raster image cannot run script (an SVG image could contain more markup: not allowed)
            return $element === 'image'
                && preg_match('#^data:image/(?:png|jpe?g|gif|webp)(?:;[\w.=-]+)*;base64,[A-Za-z0-9+/=\s]*$#Di', $attribute->value) === 1;
        }
        // Keeps the spaces of Illustrator text
        if ($attribute->namespaceURI === self::XML_NAMESPACE && $attribute->localName === 'space') {
            return in_array($attribute->value, ['default', 'preserve'], true);
        }
        // Other attributes in another namespace (xlink:href to other files, xml:base, ...) are never needed for a logo
        if ($attribute->namespaceURI !== null) {
            return false;
        }

        return in_array($name, self::ATTRIBUTES, true) && self::isSafeValue($attribute->value);
    }

    /**
     * Rejects script URLs, data URLs and every url() that is not a reference into the document (url(#id)), also when
     * hidden with whitespace, control characters or CSS escapes.
     */
    private static function isSafeValue(string $value): bool
    {
        // The URL parser strips C0 controls and spaces only at the start and end (tabs and line breaks anywhere), so the
        // whitespace removed below cannot hide anything; DEL stays and would turn "\x7f#id" into a path
        if (str_contains($value, "\x7f")) {
            return false;
        }
        // A failing regular expression (e.g. backtrack limit on huge input) returns null: treat that as unsafe
        $normalize  = static fn(string $text): ?string => ($n = preg_replace('/[\x00-\x20]+/', '', $text)) === null ? null : strtolower($n);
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
