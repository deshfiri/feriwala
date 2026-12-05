<?php

namespace App\Domain\Catalog;

use App\Support\Security\SafeHtml;

/**
 * A product's full description: formatted in the editor — headings, lists,
 * tables, quotes, links, alignment — and kept as HTML that has been through
 * {@see SafeHtml::cleanFormatted()}. A description written before the editor is
 * plain text and reads as paragraphs until it is next saved.
 *
 * Every reader gets one of two forms: {@see html()} for a page that shows the
 * formatting, {@see text()} for one that cannot (an app screen, a meta tag, the
 * plain `description` field older storefronts read), so nobody ever sees a tag.
 */
final class ProductDescription
{
    /** Characters of HTML it may hold (formatting included). */
    public const MAX_LENGTH = 100000;

    /**
     * What is written to the column, whoever writes it: the editor's HTML
     * cleaned, or text (an import, an older client) made into paragraphs.
     * Null when it says nothing.
     */
    public static function forStorage(?string $value): ?string
    {
        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));

        if ($value === '') {
            return null;
        }

        $html = SafeHtml::looksLikeHtml($value) ? SafeHtml::cleanFormatted($value) : SafeHtml::fromPlainText($value);

        return self::saysNothing($html) ? null : $html;
    }

    public static function html(?string $stored): ?string
    {
        $html = SafeHtml::looksLikeHtml($stored) ? SafeHtml::cleanFormatted($stored) : SafeHtml::fromPlainText($stored);

        return self::saysNothing($html) ? null : $html;
    }

    public static function text(?string $stored): ?string
    {
        $text = SafeHtml::looksLikeHtml($stored) ? SafeHtml::toPlainText($stored) : trim((string) $stored);

        return $text === '' ? null : $text;
    }

    /** No words, no table and no divider: an editor left empty. */
    private static function saysNothing(string $html): bool
    {
        return preg_match('#<(table|hr)\b#i', $html) !== 1
            && trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}") === '';
    }
}
