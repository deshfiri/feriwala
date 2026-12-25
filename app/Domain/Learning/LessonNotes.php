<?php

namespace App\Domain\Learning;

use App\Support\Security\SafeHtml;

/**
 * A lesson's notes, shown under its video: what it is about, the steps, tips
 * and links, written by staff in the Learning Center's rich text editor and
 * kept as HTML that has been through {@see SafeHtml::clean()}. They live in the
 * video's `description`, so a video's search still finds their words. Notes
 * written before the editor are plain text and read as paragraphs until they
 * are next saved.
 */
final class LessonNotes
{
    /** Characters of HTML they may hold, formatting included. */
    public const MAX_LENGTH = 20000;

    /**
     * What is written to the column: the editor's HTML cleaned, or text (an
     * older client) made into paragraphs. Null when they say nothing.
     */
    public static function forStorage(?string $value): ?string
    {
        return self::html($value);
    }

    /** The notes as the lesson page shows them, or null when there are none. */
    public static function html(?string $stored): ?string
    {
        $stored = trim(str_replace(["\r\n", "\r"], "\n", (string) $stored));

        if ($stored === '') {
            return null;
        }

        $html = SafeHtml::looksLikeHtml($stored) ? SafeHtml::clean($stored) : SafeHtml::fromPlainText($stored);

        return self::saysNothing($html) ? null : $html;
    }

    /** No words and no divider: an editor left empty. */
    private static function saysNothing(string $html): bool
    {
        return preg_match('#<hr\b#i', $html) !== 1
            && trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8'), " \t\n\r\0\x0B\u{00A0}") === '';
    }
}
