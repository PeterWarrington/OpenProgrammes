<?php
declare(strict_types = 1);

namespace App\Admin\Editorial;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use DOMText;

/**
 * The allow-list sanitiser for editorially authored HTML.
 *
 * ======================== WHY THIS IS HAND-WRITTEN =========================
 *
 * A block editor has to store HTML somewhere, and the only place HTML
 * legitimately lives in this schema is a prose/FAQ content block, which the
 * public templates render with `|raw`
 * (src/Ds2013/Presenters/Domain/ContentBlock/Prose/prose.html.twig,
 * .../Faq/faq.html.twig). Storing author HTML and rendering it raw without
 * sanitising it server-side is a stored-XSS hole in a publishing tool.
 *
 * There is no sanitiser library installed and none can be installed from this
 * container: `composer require` re-resolves the whole dependency set and two
 * packages are pinned to git commit refs on github.com that composer cannot
 * authenticate to. See App\Admin\Security\AdminAuthenticator for the full
 * account. So this is about two hundred lines standing in for
 * ezyang/htmlpurifier, and it is deliberately a DOM walk over an explicit
 * allow-list rather than a pile of regular expressions - a regex sanitiser
 * fails on the first input that nests or mis-nests tags, and the failure is
 * silent.
 *
 * ========================= WHAT IT ALLOWS ==================================
 *
 * EXACTLY the tags the Prose presenter will actually render. ProsePresenter
 * ::cleanupText() already runs
 *
 *     strip_tags($content, '<a><ul><ol><li><strong><em><h2><h3><h4><h5><h6><p><br>')
 *
 * at render time, so anything outside that set is thrown away on the way to
 * the page anyway; allowing more here would only mean storing markup that
 * silently disappears. What strip_tags does NOT do is remove ATTRIBUTES - it
 * keeps `<a onclick=...>` and `<a href="javascript:...">` intact - which is
 * the hole this class closes.
 *
 *   tags        a, br, em, h2, h3, h4, h5, h6, li, ol, p, strong, ul
 *   attributes  href, on `a` only
 *   href        http:, https:, mailto:, or a same-site reference beginning
 *               `/`, `#`, `./` or `../`. Every other scheme - javascript:,
 *               data:, vbscript:, file:, and anything unrecognised - loses
 *               the attribute, keeping the link text.
 *
 * Everything else is handled in one of two ways:
 *
 *   UNWRAPPED  an unknown but harmless element is replaced by its children,
 *              so `<div><b>text</b></div>` keeps "text". Losing an editor's
 *              words because they pasted from a word processor is not
 *              acceptable behaviour for a publishing tool.
 *   DROPPED    script, style, iframe, object, embed, form, input, button,
 *              select, textarea, svg, math, template, link, meta, base,
 *              frame, frameset, applet, audio, video, source, track and
 *              noscript go WITH their contents, because their contents are
 *              code, not prose.
 *
 * Comments and processing instructions are removed (a comment can carry
 * conditional-comment script in old browsers, and nothing editorial needs
 * one).
 *
 * ========================= WHAT IT DOES NOT DO =============================
 *
 * It is not a CSS sanitiser, because no attribute that can carry CSS survives
 * it. It is not an HTML tidier: it emits what libxml's HTML serialiser emits,
 * which is well-formed but not necessarily formatted. It makes no attempt to
 * preserve markup it does not allow - that is the point of an allow-list.
 *
 * Sanitising happens on the WAY IN (when an editor saves), so what is in the
 * database is already safe and the public render path is unchanged. It is
 * applied again on the way out by the block factory, so a row written by
 * anything other than Admin - an import, a hand-run UPDATE - cannot reach a
 * page unsanitised either.
 */
class HtmlSanitiser
{
    /**
     * The only elements that survive. Deliberately identical to
     * ProsePresenter::cleanupText()'s strip_tags allow-list.
     */
    private const ALLOWED_ELEMENTS = [
        'a' => ['href'],
        'br' => [],
        'em' => [],
        'h2' => [],
        'h3' => [],
        'h4' => [],
        'h5' => [],
        'h6' => [],
        'li' => [],
        'ol' => [],
        'p' => [],
        'strong' => [],
        'ul' => [],
    ];

    /**
     * Elements removed WITH their contents, because their contents are not
     * prose. Anything not listed here and not allowed above is unwrapped
     * instead, keeping its text.
     */
    private const DROPPED_WITH_CONTENTS = [
        'applet', 'audio', 'base', 'button', 'embed', 'form', 'frame', 'frameset',
        'iframe', 'input', 'link', 'math', 'meta', 'noembed', 'noframes', 'noscript',
        'object', 'option', 'param', 'script', 'select', 'source', 'style', 'svg',
        'template', 'textarea', 'track', 'video', 'xml',
    ];

    /**
     * Elements renamed to their allowed equivalent rather than unwrapped.
     *
     * `document.execCommand('bold')` in a contenteditable emits `<b>` in
     * Chromium and `<strong>` in Firefox, and a paste from a word processor
     * can produce either. Unwrapping `<b>` would silently lose the emphasis
     * depending on which browser the editor used, which is the kind of
     * difference nobody reports and everybody notices.
     */
    private const RENAMED_ELEMENTS = [
        'b' => 'strong',
        'i' => 'em',
        'h1' => 'h2', // h1 is the page title; a block heading starts at h2
    ];

    /** URL schemes a link may use. */
    private const ALLOWED_SCHEMES = ['http', 'https', 'mailto'];

    /**
     * Sanitise a fragment of editorial HTML.
     *
     * Returns '' for input with nothing in it, so an empty editor and a
     * missing field are the same thing downstream.
     */
    public function sanitise(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }

        $document = $this->parse($html);
        $root = $document->getElementsByTagName('body')->item(0);

        if (!$root instanceof DOMNode) {
            return '';
        }

        $this->clean($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        return trim($out);
    }

    /**
     * Plain text: no markup at all, entities resolved, whitespace collapsed.
     *
     * For the fields the public templates escape anyway - a caption, a table
     * cell, a quote attribution - where storing markup would only ever be
     * displayed as literal angle brackets.
     */
    public function plainText(string $text): string
    {
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);

        return trim((string) $text);
    }

    /**
     * A URL safe to put in an href, or '' if there is no such thing in the
     * input. Public because link blocks store bare URLs rather than markup
     * and need the same rule applied to them.
     */
    public function safeUrl(string $url): string
    {
        // Strip the characters a scheme can be smuggled through: tabs,
        // newlines and NULs are ignored by browsers inside a scheme, so
        // "java\tscript:alert(1)" runs. Removing them before the test means
        // the test sees what the browser will see.
        $candidate = preg_replace('/[\x00-\x20\x7F]+/', '', $url);
        $candidate = html_entity_decode((string) $candidate, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $candidate = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $candidate);

        if ($candidate === '') {
            return '';
        }

        // A same-site reference: no scheme to check.
        if (preg_match('~^(?:/|\#|\./|\.\./)~', $candidate) === 1) {
            // Protocol-relative "//evil.example" is a scheme-bearing URL
            // wearing a path's clothes.
            if (strpos($candidate, '//') === 0) {
                return '';
            }

            return $candidate;
        }

        // Anything with a colon before the first /, ? or # is declaring a
        // scheme, and it has to be one we allow.
        $colon = strpos($candidate, ':');
        if ($colon === false) {
            // A bare "example.com/page" - no scheme, no leading slash. Treat
            // it as relative, which is what a browser does.
            return $candidate;
        }

        $firstDelimiter = strcspn($candidate, '/?#');
        if ($colon > $firstDelimiter) {
            return $candidate;
        }

        $scheme = strtolower(substr($candidate, 0, $colon));

        return in_array($scheme, self::ALLOWED_SCHEMES, true) ? $candidate : '';
    }

    /**
     * Parse without touching the network or the entity resolver.
     *
     * The fragment is wrapped in a document with an explicit UTF-8 charset,
     * because loadHTML guesses Latin-1 otherwise and mangles everything
     * outside ASCII. LIBXML_NONET refuses network fetches; on PHP < 8 the
     * entity loader is disabled as well, which is what closes XXE through a
     * DOCTYPE in the input.
     */
    private function parse(string $html): DOMDocument
    {
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->preserveWhiteSpace = true;
        $document->formatOutput = false;
        $document->strictErrorChecking = false;

        $previousEntityLoader = null;
        if (PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader')) {
            $previousEntityLoader = libxml_disable_entity_loader(true);
        }
        $previousErrors = libxml_use_internal_errors(true);

        $document->loadHTML(
            '<?xml encoding="UTF-8"?><html><head><meta charset="UTF-8"></head><body>'
            . $html
            . '</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previousErrors);
        if ($previousEntityLoader !== null) {
            libxml_disable_entity_loader($previousEntityLoader);
        }

        return $document;
    }

    /**
     * Walk the children of a node, deciding one of three fates for each.
     *
     * Iterating over a snapshot of the child list rather than the live
     * NodeList is deliberate: unwrapping a node mutates the list underneath a
     * live iterator and silently skips siblings.
     */
    private function clean(DOMNode $node): void
    {
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof DOMText) {
                continue;
            }

            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction) {
                $node->removeChild($child);
                continue;
            }

            if (!$child instanceof DOMElement) {
                // CDATA, doctypes, anything else exotic: not prose.
                $node->removeChild($child);
                continue;
            }

            $name = strtolower($child->nodeName);

            if (in_array($name, self::DROPPED_WITH_CONTENTS, true)) {
                $node->removeChild($child);
                continue;
            }

            // Recurse first, so that unwrapping a parent cannot leave an
            // unvisited subtree behind it.
            $this->clean($child);

            if (isset(self::RENAMED_ELEMENTS[$name])) {
                $child = $this->rename($child, self::RENAMED_ELEMENTS[$name]);
                $name = strtolower($child->nodeName);
            }

            if (!isset(self::ALLOWED_ELEMENTS[$name])) {
                $this->unwrap($child);
                continue;
            }

            $this->stripAttributes($child, self::ALLOWED_ELEMENTS[$name]);
        }
    }

    /**
     * Replace an element with one of a different name, keeping its children.
     * Attributes are deliberately NOT carried over: the replacement's own
     * allow-list is applied by the caller, and every attribute this class
     * allows is specific to the element it sits on.
     */
    private function rename(DOMElement $element, string $name): DOMElement
    {
        $parent = $element->parentNode;
        $document = $element->ownerDocument;
        if ($parent === null || $document === null) {
            return $element;
        }

        $replacement = $document->createElement($name);
        while ($element->firstChild !== null) {
            $replacement->appendChild($element->firstChild);
        }

        $parent->replaceChild($replacement, $element);

        return $replacement;
    }

    /** Replace an element with its children, in place. */
    private function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    /**
     * @param string[] $allowed
     */
    private function stripAttributes(DOMElement $element, array $allowed): void
    {
        $names = [];
        foreach ($element->attributes as $attribute) {
            $names[] = $attribute->nodeName;
        }

        foreach ($names as $name) {
            if (!in_array(strtolower($name), $allowed, true)) {
                $element->removeAttribute($name);
                continue;
            }

            if (strtolower($name) === 'href') {
                $safe = $this->safeUrl((string) $element->getAttribute($name));
                if ($safe === '') {
                    // Keep the words, lose the link. An editor who pasted
                    // something odd gets their sentence back.
                    $element->removeAttribute($name);
                    continue;
                }
                $element->setAttribute($name, $safe);
            }
        }
    }
}
