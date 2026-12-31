<?php

namespace App\Domain\Notification;

use App\Http\Controllers\EmailFontController;
use App\Support\Media\PageFonts;

/**
 * The fonts every email is written in, Banij's own and a partner shop's alike:
 * Bangla in Li Ador Noirrit and English in Poppins, the two faces of the Banij
 * software (D132), forced on every email (Project Owner, 2026-12-31, D157).
 *
 * Each character takes its own face, whatever the email's language: a Bangla
 * product name in an English email is Li Ador Noirrit, an English word or a
 * digit in a Bangla one is Poppins. So every email names and loads both, each
 * limited by its `unicode-range`; a mail app fetches only the one it needs.
 * The email's own face stands first, and both before any system face: Apple's
 * mail apps fill a character the system face lacks from that face's own cascade
 * before trying the next family named, so a face listed after `-apple-system`
 * would never be reached there.
 *
 * The faces come from {@see EmailFontController}, which sends them as fonts
 * other origins may use; the web server's own copy in `public/fonts` does not.
 * Beside them stands a rule with `!important` over every element
 * ({@see ELEMENTS}), so nothing inside an email can bring a face of its own.
 *
 * Not every client loads a web font. Gmail and Outlook drop it and nothing an
 * email says can change that, so the list falls back to the Bangla faces the app
 * names (Noto Sans Bengali, Hind Siliguri), then to those phones and computers
 * carry (Kohinoor Bangla on Apple devices, Nirmala UI and Vrinda on Windows).
 * Outlook on Windows, which draws a family it does not have as Times New Roman,
 * is told its own list in a conditional comment, and everything else is kept
 * from it inside `@media screen`, which it ignores.
 */
final class MailFonts
{
    public const BANGLA_FACE = 'Li Ador Noirrit';

    /** The Bengali block, the danda, the joiners conjuncts need, and the dotted circle. */
    public const BANGLA_RANGE = 'U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC';

    public const ENGLISH_FACE = 'Poppins';

    /**
     * Poppins's weights the emails use: weight => the file in `public/fonts`
     * and the address's style (`/email-fonts/poppins/{style}`).
     *
     * @var array<int, string>
     */
    public const POPPINS_WEIGHTS = [400 => 'regular', 600 => 'semibold', 700 => 'bold'];

    public const ENGLISH = "'Poppins', 'Li Ador Noirrit', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', 'Hind Siliguri', 'Kohinoor Bangla', 'Nirmala UI', Vrinda, sans-serif";

    public const BANGLA = "'Li Ador Noirrit', 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', 'Hind Siliguri', 'Kohinoor Bangla', 'Nirmala UI', Vrinda, sans-serif";

    /** Outlook on Windows: faces it has, Nirmala UI first for the Bangla. */
    public const OUTLOOK_BANGLA = "'Nirmala UI', 'Segoe UI', Arial, sans-serif";

    /** The same for an English email: Segoe UI has no Bangla, so Nirmala UI is next. */
    public const OUTLOOK_ENGLISH = "'Segoe UI', 'Nirmala UI', Arial, sans-serif";

    /** Every element an email may hold words in. */
    public const ELEMENTS = 'body, table, td, th, p, a, span, div, h1, h2, h3, h4, ul, ol, li, blockquote, strong, b, em, i, u, code';

    /**
     * The weights the emails use, as the app declares them: weight => the
     * file's style and the address's (`/email-fonts/li-ador-noirrit/{style}`).
     *
     * @var array<int, array{0: string, 1: string}>
     */
    public const WEIGHTS = [400 => ['Regular', 'regular'], 600 => ['SemiBold', 'semibold'], 700 => ['Bold', 'bold']];

    public static function isBangla(?string $locale = null): bool
    {
        return str_starts_with($locale ?? app()->getLocale(), 'bn');
    }

    /**
     * The `font-family` list for an email in this language (the current one by default).
     */
    public static function stack(?string $locale = null): string
    {
        return self::isBangla($locale) ? self::BANGLA : self::ENGLISH;
    }

    /**
     * What an email's `<head>` needs: both faces, the rule that puts every
     * element in them, and Outlook's own list. A face whose files are missing
     * is left out, so the list simply moves on.
     */
    public static function head(?string $locale = null): string
    {
        $faces = '';

        foreach (self::POPPINS_WEIGHTS as $weight => $style) {
            if (self::poppinsFile($style) === null) {
                continue;
            }

            $url = route('email-fonts.poppins', $style);
            $faces .= "@font-face { font-family: '".self::ENGLISH_FACE."'; src: url('{$url}') format('woff2'); font-weight: {$weight}; font-style: normal; font-display: swap; unicode-range: ".PageFonts::LATIN."; }\n";
        }

        foreach (self::WEIGHTS as $weight => [, $style]) {
            if (self::fontFile($style) === null) {
                continue;
            }

            $url = route('email-fonts.show', $style);
            $faces .= "@font-face { font-family: '".self::BANGLA_FACE."'; src: url('{$url}') format('truetype'); font-weight: {$weight}; font-style: normal; font-display: swap; unicode-range: ".self::BANGLA_RANGE."; }\n";
        }

        $forced = self::ELEMENTS.' { font-family: '.self::stack($locale).' !important; }';
        $outlook = self::ELEMENTS.' { font-family: '.(self::isBangla($locale) ? self::OUTLOOK_BANGLA : self::OUTLOOK_ENGLISH).' !important; }';

        // Two blocks: a mail app that refuses the faces may drop the whole block they are in.
        return ($faces === '' ? '' : "<style>\n@media screen {\n{$faces}}\n</style>\n")
            ."<style>\n@media screen {\n{$forced}\n}\n</style>\n"
            ."<!--[if mso]><style>{$outlook}</style><![endif]-->\n";
    }

    /**
     * Poppins's file behind an address's style, or null when there is no such
     * style or its file is missing.
     */
    public static function poppinsFile(string $style): ?string
    {
        $weight = array_search($style, self::POPPINS_WEIGHTS, true);

        if ($weight === false) {
            return null;
        }

        $path = public_path("fonts/poppins-{$weight}.woff2");

        return is_file($path) ? $path : null;
    }

    /**
     * The font file behind an address's style (`regular`, `semibold`, `bold`),
     * or null when there is no such style or its file is missing.
     */
    public static function fontFile(string $style): ?string
    {
        foreach (self::WEIGHTS as [$name, $slug]) {
            if ($slug === $style) {
                $path = public_path("fonts/Li Ador Noirrit {$name}.ttf");

                return is_file($path) ? $path : null;
            }
        }

        return null;
    }
}
