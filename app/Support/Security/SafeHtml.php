<?php

namespace App\Support\Security;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;

/**
 * Rich text, made safe to put on somebody's page.
 *
 * An allow-list, never a block-list: paragraphs, line breaks, headings (h2–h4),
 * bold, italic, underline, lists, quotes, rules and links survive; every other
 * element is unwrapped to its text, and script, style and embedded content are
 * dropped with everything inside them. No attribute survives except a link's
 * `href`, and only when it is `https`, `http`, `mailto`, `tel` or a path on the
 * same site — never `javascript:`, `data:` or a protocol-relative address.
 * External links open in a new tab without handing the destination the page.
 *
 * Built on PHP's own DOM parser: no package, nothing to keep patched.
 */
final class SafeHtml
{
    /** @var list<string> */
    private const ALLOWED = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'a', 'blockquote', 'hr'];

    /** @var list<string> */
    private const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'form', 'input', 'button', 'textarea', 'select'];

    public static function clean(?string $html): string
    {
        $html = trim((string) $html);

        if ($html === '') {
            return '';
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        // The XML declaration tells the parser the input is UTF-8 (Bangla included).
        $document->loadHTML('<?xml encoding="UTF-8"><div id="safe-html-root">'.$html.'</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->getElementById('safe-html-root');

        if (! $root instanceof DOMElement) {
            return '';
        }

        self::walk($root);

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        // Empty paragraphs an editor leaves behind say nothing.
        $out = (string) preg_replace('#<p>(\s|&nbsp;|<br>)*</p>#u', '', $out);

        return trim($out);
    }

    /**
     * Text as it was typed (older policies), made into the same HTML: a blank
     * line starts a new paragraph, a single line break stays one.
     */
    public static function fromPlainText(?string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", (string) $text));

        if ($text === '') {
            return '';
        }

        $paragraphs = preg_split('/\n{2,}/', $text) ?: [];

        return implode('', array_map(
            static fn (string $paragraph) => '<p>'.nl2br(htmlspecialchars(trim($paragraph), ENT_QUOTES | ENT_HTML5, 'UTF-8'), false).'</p>',
            array_filter($paragraphs, static fn (string $p) => trim($p) !== ''),
        ));
    }

    /**
     * The words alone, a blank line between blocks, for a reader that shows
     * text and not HTML.
     */
    public static function toPlainText(?string $html): string
    {
        $text = (string) preg_replace(['#<br\s*/?>\s*#i', '#<li\b[^>]*>#i', '#</(p|h[2-4]|blockquote|ul|ol)>\s*|<hr\s*/?>#i', '#</li>\s*#i'], ["\n", '• ', "\n\n", "\n"], self::clean($html));
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /** Whether a stored value is HTML rather than text typed before the editor. */
    public static function looksLikeHtml(?string $value): bool
    {
        // Saved by the editor, a page always starts with a block (paragraph,
        // heading, list, quote, rule). Anything else is text from before the
        // editor, whatever angle brackets it happens to contain.
        return is_string($value) && preg_match('#^\s*<(p|h[2-4]|ul|ol|blockquote|hr)\b#i', $value) === 1;
    }

    /**
     * The editor's HTML, cleaned, and starting with a block: text typed
     * before the first paragraph or heading becomes a paragraph of its own,
     * so what is kept is always recognisable as HTML ({@see looksLikeHtml()}).
     */
    public static function cleanBlocks(?string $html): string
    {
        $clean = self::clean($html);

        if ($clean === '' || self::looksLikeHtml($clean)) {
            return $clean;
        }

        $first = preg_match('#<(p|h[2-4]|ul|ol|blockquote|hr)\b#i', $clean, $match, PREG_OFFSET_CAPTURE) === 1 ? (int) $match[0][1] : strlen($clean);
        $leading = substr($clean, 0, $first);

        return '<p>'.trim($leading).'</p>'.substr($clean, $first);
    }

    private static function walk(DOMNode $node): void
    {
        // A static copy: the loop below changes the list it walks.
        $children = iterator_to_array($node->childNodes);

        foreach ($children as $child) {
            if ($child instanceof DOMText) {
                continue;
            }

            if (! $child instanceof DOMElement) {
                // Comments, processing instructions, CDATA: never kept.
                $node->removeChild($child);

                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROPPED, true)) {
                $node->removeChild($child);

                continue;
            }

            self::walk($child);

            if (! in_array($tag, self::ALLOWED, true)) {
                // Unwrapped: its (already cleaned) children take its place.
                while ($child->firstChild !== null) {
                    $node->insertBefore($child->firstChild, $child);
                }

                $node->removeChild($child);

                continue;
            }

            $href = $tag === 'a' ? self::href($child->getAttribute('href')) : null;

            foreach (iterator_to_array($child->attributes ?? []) as $attribute) {
                $child->removeAttribute($attribute->nodeName);
            }

            if ($tag === 'a') {
                if ($href === null) {
                    // A link to nowhere safe is just its words.
                    while ($child->firstChild !== null) {
                        $node->insertBefore($child->firstChild, $child);
                    }

                    $node->removeChild($child);

                    continue;
                }

                $child->setAttribute('href', $href);

                if (preg_match('#^https?://#i', $href) === 1) {
                    $child->setAttribute('target', '_blank');
                    $child->setAttribute('rel', 'noopener noreferrer nofollow');
                }
            }
        }
    }

    private static function href(string $href): ?string
    {
        $href = trim(html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($href === '' || strlen($href) > 2048 || preg_match('/[\x00-\x1f\x7f\\\\]/', $href) === 1) {
            return null;
        }

        if (str_starts_with($href, '/')) {
            return str_starts_with($href, '//') ? null : $href;
        }

        if (preg_match('#^(https?://[^\s"\'<>]+|mailto:[^\s"\'<>]+|tel:\+?[0-9\s\-()]+)$#i', $href) !== 1) {
            return null;
        }

        return $href;
    }
}
