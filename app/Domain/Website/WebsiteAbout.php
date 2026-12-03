<?php

namespace App\Domain\Website;

use App\Support\Security\SafeHtml;

/**
 * A shop's About page text: formatted in the editor, kept as HTML that has been
 * through {@see SafeHtml}. Text typed before the editor is plain, and stays so
 * until it is next saved. Storefronts and apps from before the editor are given
 * the words alone, so they never show a tag.
 */
final class WebsiteAbout
{
    /** Characters of HTML it may hold (formatting included). */
    public const MAX_LENGTH = 60000;

    /** As the editor sent it, made safe; null when it says nothing. */
    public static function fromEditor(?string $value): ?string
    {
        $html = SafeHtml::cleanBlocks($value);

        return trim(strip_tags($html)) === '' ? null : $html;
    }

    /**
     * Plain text from an app without the editor. Sending back the words it was
     * given is not a change, and keeps their formatting.
     */
    public static function fromText(?string $value, ?string $current): ?string
    {
        $value = trim(str_replace(["\r\n", "\r"], "\n", (string) $value));

        if ($value === (string) self::text($current)) {
            return $current;
        }

        return $value === '' ? null : SafeHtml::fromPlainText($value);
    }

    public static function html(?string $stored): ?string
    {
        $html = SafeHtml::looksLikeHtml($stored) ? SafeHtml::clean($stored) : SafeHtml::fromPlainText($stored);

        return $html === '' ? null : $html;
    }

    public static function text(?string $stored): ?string
    {
        $text = SafeHtml::looksLikeHtml($stored) ? SafeHtml::toPlainText($stored) : trim((string) $stored);

        return $text === '' ? null : $text;
    }
}
