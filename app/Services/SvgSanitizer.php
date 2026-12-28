<?php

namespace App\Services;

use DOMDocument;
use DOMElement;
use DOMXPath;
use InvalidArgumentException;

/**
 * SvgSanitizer — strip active content from uploaded SVG files.
 *
 * Uploaded SVGs (site logo, favicon, media library) are stored on the public
 * disk and served as static files from the site's own domain. An SVG is XML
 * that can carry <script>, event handlers, javascript: links and
 * <foreignObject> HTML — opened directly, that script would run on the
 * site's origin (stored XSS). Only admins can upload, but a compromised or
 * careless admin account (or an SVG downloaded from the internet and
 * re-uploaded as a "logo") must not be able to plant script on the domain.
 *
 * Approach: parse with DOMDocument (no external entities, no network),
 * remove dangerous elements/attributes, and fail closed — anything that is
 * not well-formed SVG is rejected instead of stored. Legitimate logo
 * artwork (paths, gradients, defs/use, clip paths, masks, <style> classes,
 * text, https links, embedded raster images) is preserved.
 *
 * This is intentionally dependency-free; composer.json has no SVG
 * sanitizer package and the surface here is small and test-covered.
 */
class SvgSanitizer
{
    /**
     * Elements that can execute script, embed foreign content, or submit
     * forms. Removed wherever they appear in the tree.
     *
     * @var array<int, string> lowercase local names
     */
    private const BLOCKED_ELEMENTS = [
        'script', 'foreignobject', 'iframe', 'frame', 'frameset', 'object',
        'embed', 'applet', 'form', 'input', 'button', 'textarea', 'select',
        'link', 'meta', 'base', 'audio', 'video', 'source', 'track',
        'animate', 'animatecolor', 'set', 'handler', 'listener',
    ];

    /**
     * Attributes whose value is a URL and therefore needs scheme checking.
     *
     * @var array<int, string> lowercase attribute names
     */
    private const URL_ATTRIBUTES = [
        'href', 'xlink:href', 'src', 'action', 'formaction', 'poster',
        'data', 'background', 'ping', 'cite', 'longdesc', 'usemap',
        'profile', 'manifest', 'code', 'codebase', 'dynsrc', 'lowsrc',
    ];

    /**
     * Elements that load a referenced resource. Their href may only point
     * inside the document (#id) or at an embedded raster image — never at
     * an external URL (tracking / content the uploader does not control).
     *
     * @var array<int, string> lowercase local names
     */
    private const RESOURCE_ELEMENTS = ['image', 'use', 'feimage', 'mpath'];

    /**
     * Sanitize an SVG document and return the cleaned markup.
     *
     * @throws InvalidArgumentException when the input is not well-formed SVG
     *                                  (fail closed: the upload is rejected)
     */
    public static function sanitize(string $svg): string
    {
        // Strip a UTF-8 BOM; DOMDocument would otherwise choke on it.
        if (str_starts_with($svg, "\xEF\xBB\xBF")) {
            $svg = substr($svg, 3);
        }

        if (trim($svg) === '' || strlen($svg) > 10 * 1024 * 1024) {
            throw new InvalidArgumentException('File SVG kosong atau terlalu besar.');
        }

        // DOCTYPE internal subsets are the XXE / entity-expansion vector.
        // Legitimate logo SVGs never need one.
        if (preg_match('/<!ENTITY/i', $svg) === 1
            || preg_match('/<!DOCTYPE[^>]*\[/is', $svg) === 1) {
            throw new InvalidArgumentException('File SVG dengan deklarasi ENTITY tidak diizinkan.');
        }

        $previous = libxml_use_internal_errors(true);

        try {
            $dom = new DOMDocument();
            // NONET: never fetch external DTDs/entities over the network.
            // Deliberately no LIBXML_NOENT / DTDLOAD: entities are not expanded.
            $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        $root = $loaded ? $dom->documentElement : null;

        if (! $root instanceof DOMElement || strtolower($root->localName) !== 'svg') {
            throw new InvalidArgumentException('File yang diunggah bukan SVG yang valid.');
        }

        // Drop any DOCTYPE (external DTD references included) and every
        // processing instruction / comment — an xml-stylesheet PI can pull
        // in external XSLT/CSS.
        if ($dom->doctype !== null) {
            $dom->removeChild($dom->doctype);
        }

        $xpath = new DOMXPath($dom);
        foreach (iterator_to_array($xpath->query('//processing-instruction() | //comment()') ?: []) as $node) {
            $node->parentNode?->removeChild($node);
        }

        // Snapshot the element list first: we mutate the tree while walking.
        $elements = iterator_to_array($dom->getElementsByTagName('*'));

        foreach ($elements as $element) {
            if (! $element instanceof DOMElement || $element->parentNode === null) {
                continue; // already removed with an ancestor
            }

            $name = strtolower($element->localName);

            if (in_array($name, self::BLOCKED_ELEMENTS, true)) {
                $element->parentNode->removeChild($element);
                continue;
            }

            if ($name === 'style' && self::cssIsDangerous($element->textContent)) {
                $element->parentNode->removeChild($element);
                continue;
            }

            self::cleanAttributes($element, $name);
        }

        $clean = $dom->saveXML($root);

        if ($clean === false || trim($clean) === '') {
            throw new InvalidArgumentException('File SVG tidak dapat diproses.');
        }

        return $clean;
    }

    /**
     * Remove event handlers, dangerous URLs and dangerous CSS from one
     * element's attribute list.
     */
    private static function cleanAttributes(DOMElement $element, string $elementName): void
    {
        // Snapshot: removing attributes while iterating the live map skips some.
        $attributes = [];
        foreach ($element->attributes ?? [] as $attribute) {
            $attributes[] = $attribute;
        }

        foreach ($attributes as $attribute) {
            $name = strtolower($attribute->nodeName);
            $value = (string) $attribute->nodeValue;

            // Event handlers: onclick, onload, onerror, ...
            if (str_starts_with($name, 'on')) {
                $element->removeAttributeNode($attribute);
                continue;
            }

            // Scriptable schemes smuggled into any attribute value.
            $compact = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $value));
            if (str_contains($compact, 'javascript:')
                || str_contains($compact, 'vbscript:')
                || str_contains($compact, 'data:text/html')) {
                $element->removeAttributeNode($attribute);
                continue;
            }

            if (in_array($name, self::URL_ATTRIBUTES, true)
                && ! self::urlIsSafe($value, $elementName)) {
                $element->removeAttributeNode($attribute);
                continue;
            }

            // Inline CSS and presentation attributes referencing paint servers
            // may only reference fragments inside this document: url(#id).
            if (($name === 'style' && self::cssIsDangerous($value))
                || (str_contains(strtolower($value), 'url(')
                    && preg_match('/url\(\s*[\'"]?\s*(?!#)/i', $value) === 1)) {
                $element->removeAttributeNode($attribute);
            }
        }
    }

    /**
     * Whether a URL attribute value is safe for the element carrying it.
     */
    private static function urlIsSafe(string $url, string $elementName): bool
    {
        $trimmed = trim($url);

        if ($trimmed === '') {
            return false;
        }

        // Internal fragment reference (gradients, clip paths, <use>, anchors).
        if (str_starts_with($trimmed, '#')) {
            return true;
        }

        $isResource = in_array($elementName, self::RESOURCE_ELEMENTS, true);

        // Embedded raster image — the one data: URL a logo may legitimately
        // carry. data:image/svg+xml is refused: nested SVG is exactly what
        // we are sanitizing.
        if (preg_match('/^data:image\/(png|jpeg|gif|webp)[;,]/i', $trimmed) === 1) {
            return $isResource;
        }

        // Resource-loading elements get nothing else: no external files.
        if ($isResource) {
            return false;
        }

        // Links (<a> and friends): web/mail/phone schemes and relative paths.
        if (str_starts_with($trimmed, '//')) {
            return true; // protocol-relative, inherits https on the site
        }

        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $trimmed, $matches) === 1) {
            return in_array(strtolower($matches[1]), ['http', 'https', 'mailto', 'tel'], true);
        }

        return true; // relative path, no scheme
    }

    /**
     * Whether a CSS block (style element or attribute) contains anything
     * beyond plain presentation: imports, scriptable URLs, legacy IE
     * expressions/behaviors, or external url() references.
     */
    private static function cssIsDangerous(string $css): bool
    {
        $compact = strtolower((string) preg_replace('/[\x00-\x20]+/', '', $css));

        if (str_contains($compact, '@import')
            || str_contains($compact, 'expression(')
            || str_contains($compact, 'javascript:')
            || str_contains($compact, 'vbscript:')
            || str_contains($compact, '-moz-binding')
            || str_contains($compact, 'behavior:')) {
            return true;
        }

        // url(...) may only reference fragments inside this document.
        return preg_match('/url\(\s*[\'"]?\s*(?!#)/i', $css) === 1;
    }
}
