<?php

namespace App\Service;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Cleans an uploaded SVG logo with an allow-list: only drawing elements and presentation attributes survive.
 * Everything that can run script, load other resources or link somewhere is removed — scripts, foreignObject,
 * images, links, animations (they can set href at runtime), href/xlink:href, event handlers, external url(),
 * comments, processing instructions and the DOCTYPE.
 *
 * The logo is shown via <img>, where browsers never run scripts; the cleaning matters when the file is opened
 * directly from /uploads, which shares the app's origin.
 */
final class SvgSanitizer
{
    private const string SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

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
        // No LIBXML_NOENT (entities stay unexpanded) and no network access
        $loaded = $dom->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->documentElement;
        if (!$loaded || !$root instanceof DOMElement || $root->namespaceURI !== self::SVG_NAMESPACE || strtolower($root->localName) !== 'svg') {
            throw self::notAnSvg();
        }

        // DOCTYPE, comments and processing instructions (e.g. xml-stylesheet) next to the root
        foreach (iterator_to_array($dom->childNodes) as $node) {
            if ($node !== $root) {
                $dom->removeChild($node);
            }
        }

        $this->clean($root);

        return (string) $dom->saveXML($root);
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

        foreach (iterator_to_array($element->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                if ($this->isAllowedElement($child)) {
                    $this->clean($child);
                } else {
                    $element->removeChild($child);
                }
            } elseif (!$this->isAllowedText($child, $element)) {
                $element->removeChild($child);
            }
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
     * Text and CDATA only (no comments or processing instructions); in <style> only CSS without external resources.
     */
    private function isAllowedText(DOMNode $node, DOMElement $parent): bool
    {
        if ($node->nodeType !== XML_TEXT_NODE && $node->nodeType !== XML_CDATA_SECTION_NODE) {
            return false;
        }

        return strtolower($parent->localName) !== 'style' || self::isSafeValue((string) $node->nodeValue);
    }

    /**
     * Rejects script URLs, data URLs and every url() that is not a reference into the document (url(#id)), also when
     * hidden with whitespace, control characters or CSS escapes.
     */
    private static function isSafeValue(string $value): bool
    {
        $normalized = strtolower((string) preg_replace('/[\x00-\x20\x7f]+/', '', $value));

        if (str_contains($normalized, '\\')) {
            return false;
        }

        foreach (['javascript:', 'vbscript:', 'data:', 'expression(', '@import', 'behavior:', '-moz-binding'] as $needle) {
            if (str_contains($normalized, $needle)) {
                return false;
            }
        }

        preg_match_all('/url\(([^)]*)\)/', $normalized, $matches);
        foreach ($matches[1] as $target) {
            if (!str_starts_with(trim($target, '\'"'), '#')) {
                return false;
            }
        }

        // An unterminated url( would hide its target from the check above
        return substr_count($normalized, 'url(') === count($matches[1]);
    }
}
