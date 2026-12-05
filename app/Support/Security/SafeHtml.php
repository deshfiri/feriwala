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
 * dropped with everything inside them.
 *
 * What a browser's editor or a pasted document means is kept, in those tags: a
 * line the browser made a `div` (Chrome does, on Enter) becomes a paragraph,
 * bold, italic or underline written as a style becomes `strong`, `em` or `u`,
 * and words left outside any block become a paragraph of their own. No attribute survives except a link's
 * `href`, and only when it is `https`, `http`, `mailto`, `tel` or a path on the
 * same site — never `javascript:`, `data:` or a protocol-relative address.
 * External links open in a new tab without handing the destination the page.
 *
 * The formatted profile ({@see cleanFormatted()}, for product descriptions)
 * keeps more: tables (cells with their span), strikethrough, sub- and
 * superscript, and text alignment — `text-align` alone, never any other style.
 *
 * Built on PHP's own DOM parser: no package, nothing to keep patched.
 */
final class SafeHtml
{
    /** @var list<string> */
    private const ALLOWED = ['p', 'br', 'strong', 'b', 'em', 'i', 'u', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'a', 'blockquote', 'hr'];

    /** Boxes that mean "a line" or "a part": a paragraph, unless they hold blocks. @var list<string> */
    private const BOXES = ['div', 'section', 'article', 'header', 'footer', 'main', 'aside', 'address', 'figure', 'figcaption', 'center', 'td', 'th', 'dd', 'dt', 'pre'];

    /** @var list<string> */
    private const BLOCKS = ['p', 'h2', 'h3', 'h4', 'ul', 'ol', 'li', 'blockquote', 'hr'];

    /**
     * What the formatted profile keeps on top of {@see ALLOWED}.
     *
     * @var list<string>
     */
    private const FORMATTED_ALLOWED = ['s', 'del', 'sub', 'sup', 'table', 'thead', 'tbody', 'tr', 'th', 'td'];

    /**
     * Elements that may carry an alignment in the formatted profile.
     *
     * @var list<string>
     */
    private const ALIGNABLE = ['p', 'h2', 'h3', 'h4', 'th', 'td'];

    /** @var list<string> */
    private const DROPPED = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'template', 'noscript', 'head', 'title', 'meta', 'link', 'form', 'input', 'button', 'textarea', 'select'];

    /** Whether the formatted profile is in force, for the clean under way. */
    private static bool $formatted = false;

    /**
     * The editor's HTML, cleaned with the formatted profile: everything
     * {@see cleanBlocks()} keeps, plus tables, strikethrough, sub- and
     * superscript and text alignment. For product descriptions.
     */
    public static function cleanFormatted(?string $html): string
    {
        $previous = self::$formatted;
        self::$formatted = true;

        try {
            return self::cleanBlocks($html);
        } finally {
            self::$formatted = $previous;
        }
    }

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
        self::wrapLooseWords($root);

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
        // A list item the editor wrapped in a paragraph is still one line.
        $html = (string) preg_replace(['#<li\b[^>]*>\s*<p>#i', '#</p>\s*</li>#i'], ['<li>', '</li>'], self::clean($html));
        $text = (string) preg_replace(['#<br\s*/?>\s*#i', '#<li\b[^>]*>#i', '#</li>\s*#i', '#</(p|h[2-4]|blockquote|ul|ol)>\s*|<hr\s*/?>#i'], ["\n", '• ', "\n", "\n\n"], $html);
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return trim((string) preg_replace('/\n{3,}/', "\n\n", $text));
    }

    /** Whether a stored value is HTML rather than text typed before the editor. */
    public static function looksLikeHtml(?string $value): bool
    {
        // Saved by the editor, a page always starts with a block (paragraph,
        // heading, list, quote, rule). Anything else is text from before the
        // editor, whatever angle brackets it happens to contain.
        return is_string($value) && preg_match('#^\s*<(p|h[2-4]|ul|ol|blockquote|hr|table)\b#i', $value) === 1;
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

        $first = preg_match('#<(p|h[2-4]|ul|ol|blockquote|hr|table)\b#i', $clean, $match, PREG_OFFSET_CAPTURE) === 1 ? (int) $match[0][1] : strlen($clean);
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

            if (in_array($tag, self::DROPPED, true) || (self::$formatted && in_array($tag, ['colgroup', 'col'], true))) {
                // A table's column widths are layout, not words.
                $node->removeChild($child);

                continue;
            }

            self::walk($child);

            $child = self::translate($node, $child, $tag);

            if ($child === null) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (! in_array($tag, self::allowed(), true)) {
                // Unwrapped: its (already cleaned) children take its place.
                self::unwrap($node, $child);

                continue;
            }

            $href = $tag === 'a' ? self::href($child->getAttribute('href')) : null;
            $kept = self::$formatted ? self::formattedAttributes($child, $tag) : [];

            foreach (iterator_to_array($child->attributes ?? []) as $attribute) {
                $child->removeAttribute($attribute->nodeName);
            }

            foreach ($kept as $name => $value) {
                $child->setAttribute($name, $value);
            }

            if ($tag === 'a') {
                if ($href === null) {
                    // A link to nowhere safe is just its words.
                    self::unwrap($node, $child);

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

    /**
     * What the element means, in the tags kept: a box as a paragraph (or a
     * line break inside a paragraph, heading or list item), a styled `span` as
     * bold, italic or underline, other headings as the nearest one kept. Null
     * when it was unwrapped here.
     */
    private static function translate(DOMNode $parent, DOMElement $element, string $tag): ?DOMElement
    {
        if ($tag === 'h1') {
            return self::rename($element, 'h2');
        }

        if ($tag === 'h5' || $tag === 'h6') {
            return self::rename($element, 'h4');
        }

        if (self::$formatted && $tag === 'strike') {
            return self::rename($element, 's');
        }

        if (self::$formatted && $tag === 'tfoot') {
            return self::rename($element, 'tbody');
        }

        $style = self::style($element);

        if (in_array($tag, self::boxes(), true)) {
            $parentTag = $parent instanceof DOMElement ? strtolower($parent->tagName) : '';

            if (! in_array($parentTag, self::boxes(), true) && ! in_array($parentTag, ['blockquote', ...self::cells()], true)) {
                // A line inside a paragraph, heading or list item: a line break.
                if (self::hasWordsBefore($element) && $element->ownerDocument !== null) {
                    $parent->insertBefore($element->ownerDocument->createElement('br'), $element);
                }

                self::unwrap($parent, $element);

                return null;
            }

            foreach ($element->childNodes as $inside) {
                if ($inside instanceof DOMElement && in_array(strtolower($inside->tagName), self::blocks(), true)) {
                    self::unwrap($parent, $element);

                    return null;
                }
            }

            return self::styled(self::rename($element, 'p'), $style, true);
        }

        if (($tag === 'b' || $tag === 'strong') && preg_match('/font-weight:\s*(normal|[1-4]00)\b/', $style) === 1) {
            // Google Docs wraps a whole copied document in a "not bold" <b>.
            self::unwrap($parent, $element);

            return null;
        }

        if ($tag === 'span' || $tag === 'font') {
            $styled = self::styled($element, $style, false);

            if ($styled === $element) {
                self::unwrap($parent, $element);

                return null;
            }

            return $styled;
        }

        return $element;
    }

    /**
     * Bold, italic and underline written as a style, as `strong`, `em` and
     * `u`: around the element's words when it is kept (a paragraph), in its
     * place when it is not (a `span`). The element itself when it has none.
     */
    private static function styled(DOMElement $element, string $style, bool $keep): DOMElement
    {
        $tags = [];

        if (preg_match('/font-weight:\s*(bold|bolder|[6-9]00)\b/', $style) === 1) {
            $tags[] = 'strong';
        }

        if (preg_match('/font-style:\s*(italic|oblique)/', $style) === 1) {
            $tags[] = 'em';
        }

        if (preg_match('/text-decoration(-line)?:[^;]*underline/', $style) === 1) {
            $tags[] = 'u';
        }

        $document = $element->ownerDocument;

        if ($tags === [] || $document === null) {
            return $element;
        }

        $outer = $document->createElement($tags[0]);
        $inner = $outer;

        foreach (array_slice($tags, 1) as $tag) {
            $inner = $inner->appendChild($document->createElement($tag));
        }

        while ($element->firstChild !== null) {
            $inner->appendChild($element->firstChild);
        }

        if ($keep) {
            $element->appendChild($outer);

            return $element;
        }

        $element->parentNode?->replaceChild($outer, $element);

        return $outer;
    }

    /** The element's inline style, lower case, spaces kept as they were. */
    private static function style(DOMElement $element): string
    {
        return strtolower($element->getAttribute('style'));
    }

    private static function rename(DOMElement $element, string $tag): DOMElement
    {
        $document = $element->ownerDocument;

        if ($document === null || $element->parentNode === null) {
            return $element;
        }

        $renamed = $document->createElement($tag);

        foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
            $renamed->setAttribute($attribute->nodeName, (string) $attribute->nodeValue);
        }

        while ($element->firstChild !== null) {
            $renamed->appendChild($element->firstChild);
        }

        $element->parentNode->replaceChild($renamed, $element);

        return $renamed;
    }

    /** Its (already cleaned) children take its place. */
    private static function unwrap(DOMNode $parent, DOMElement $element): void
    {
        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    private static function hasWordsBefore(DOMNode $node): bool
    {
        for ($before = $node->previousSibling; $before !== null; $before = $before->previousSibling) {
            if ($before instanceof DOMElement && strtolower($before->tagName) === 'br') {
                return false;
            }

            if (trim((string) $before->textContent) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Words and inline tags left between blocks (the first line Chrome types
     * before its first paragraph, say) become a paragraph of their own, so
     * every line keeps its own space.
     */
    private static function wrapLooseWords(DOMElement $root): void
    {
        $document = $root->ownerDocument;

        if ($document === null) {
            return;
        }

        // First the runs of non-block nodes between blocks, then each run on its own.
        $runs = [[]];
        $current = 0;

        foreach (iterator_to_array($root->childNodes) as $child) {
            if ($child instanceof DOMElement && in_array(strtolower($child->tagName), self::blocks(), true)) {
                $runs[++$current] = [];
            } else {
                $runs[$current][] = $child;
            }
        }

        foreach ($runs as $run) {
            if ($run === []) {
                continue;
            }

            $words = implode('', array_map(static fn (DOMNode $node): string => (string) $node->textContent, $run));

            if (trim($words) === '') {
                // Whitespace and stray line breaks between blocks say nothing.
                foreach ($run as $node) {
                    $root->removeChild($node);
                }

                continue;
            }

            $paragraph = $document->createElement('p');
            $root->insertBefore($paragraph, $run[0]);

            foreach ($run as $node) {
                $paragraph->appendChild($node);
            }
        }
    }

    /** @return list<string> */
    private static function allowed(): array
    {
        return self::$formatted ? [...self::ALLOWED, ...self::FORMATTED_ALLOWED] : self::ALLOWED;
    }

    /**
     * Boxes made paragraphs: a table cell is kept as a cell in the formatted profile.
     *
     * @return list<string>
     */
    private static function boxes(): array
    {
        return self::$formatted ? array_values(array_diff(self::BOXES, self::cells())) : self::BOXES;
    }

    /** @return list<string> */
    private static function blocks(): array
    {
        return self::$formatted ? [...self::BLOCKS, 'table'] : self::BLOCKS;
    }

    /**
     * Table cells, when they are kept.
     *
     * @return list<string>
     */
    private static function cells(): array
    {
        return self::$formatted ? ['td', 'th'] : [];
    }

    /**
     * The attributes the formatted profile keeps: a cell's span (1–20), and
     * a block's alignment — centre, right or justify, written back as the one
     * declaration, so no other style rides along.
     *
     * @return array<string, string>
     */
    private static function formattedAttributes(DOMElement $element, string $tag): array
    {
        $kept = [];

        if (in_array($tag, self::cells(), true)) {
            foreach (['colspan', 'rowspan'] as $span) {
                $value = trim($element->getAttribute($span));

                if (preg_match('/^[0-9]{1,2}$/', $value) === 1 && (int) $value > 1 && (int) $value <= 20) {
                    $kept[$span] = (string) (int) $value;
                }
            }
        }

        if (in_array($tag, self::ALIGNABLE, true)
            && preg_match('/(?:^|;)\s*text-align\s*:\s*(center|right|justify)\s*(?:;|$)/', self::style($element), $match) === 1) {
            $kept['style'] = 'text-align: '.$match[1];
        }

        return $kept;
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
