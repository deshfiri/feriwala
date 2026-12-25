<?php

namespace App\Domain\Notification;

use App\Http\Controllers\EmailFontController;

/**
 * The fonts every email is written in, Banij's own and a partner shop's alike.
 *
 * A Bangla email is set in Li Ador Noirrit, the Bangla face of the Banij
 * software itself (resources/views/app.blade.php), served from `public/fonts`.
 * It comes first, limited by its `unicode-range` to the Bengali block, so the
 * English words and digits in it keep the system faces English emails use. It
 * has to come first: Apple's mail apps fill a character the system face lacks
 * from that face's own cascade before trying the next family named, so a
 * Bengali face listed after `-apple-system` would never be reached there.
 * The face is loaded from {@see EmailFontController}, which sends it as a font
 * other origins may use; the web server's own copy in `public/fonts` does not.
 *
 * Not every client loads a web font. Gmail and Outlook drop it, so the list
 * falls back to the Bangla faces the app names (Noto Sans Bengali, Hind
 * Siliguri), then to those phones and computers carry (Kohinoor Bangla on Apple
 * devices, Nirmala UI and Vrinda on Windows). Outlook on Windows, which draws a
 * family it does not have as Times New Roman, is told its own list in a
 * conditional comment, and the `@font-face` is kept from it inside
 * `@media screen`, which it ignores.
 *
 * English is set in Poppins, the English face of the Banij software, in every
 * email (Project Owner, 2026-12-26: Poppins for English and Li Ador Noirrit for
 * Bangla, everywhere). A Bangla email names Poppins right after Li Ador
 * Noirrit, so its English words and digits are Poppins too. Poppins is loaded
 * the same way, from {@see EmailFontController}; a client that drops web fonts
 * falls back to the system faces as before.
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

    public const ENGLISH = "'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', sans-serif";

    public const BANGLA = "'Li Ador Noirrit', 'Poppins', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, 'Noto Sans Bengali', 'Hind Siliguri', 'Kohinoor Bangla', 'Nirmala UI', Vrinda, sans-serif";

    /** Outlook on Windows: faces it has, Nirmala UI first for the Bangla. */
    public const OUTLOOK_BANGLA = "'Nirmala UI', 'Segoe UI', Arial, sans-serif";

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
     * What an email's `<head>` needs: Poppins for its English, and for a
     * Bangla email Li Ador Noirrit and Outlook's own list. A face whose files
     * are missing is left out, so the list simply moves on.
     */
    public static function head(?string $locale = null): string
    {
        $faces = '';

        foreach (self::POPPINS_WEIGHTS as $weight => $style) {
            if (self::poppinsFile($style) === null) {
                continue;
            }

            $url = route('email-fonts.poppins', $style);
            $faces .= "@font-face { font-family: '".self::ENGLISH_FACE."'; src: url('{$url}') format('woff2'); font-weight: {$weight}; font-style: normal; font-display: swap; }\n";
        }

        if (! self::isBangla($locale)) {
            return $faces === '' ? '' : "<style>\n@media screen {\n{$faces}}\n</style>\n";
        }

        foreach (self::WEIGHTS as $weight => [, $style]) {
            if (self::fontFile($style) === null) {
                continue;
            }

            $url = route('email-fonts.show', $style);
            $faces .= "@font-face { font-family: '".self::BANGLA_FACE."'; src: url('{$url}') format('truetype'); font-weight: {$weight}; font-style: normal; font-display: swap; unicode-range: ".self::BANGLA_RANGE."; }\n";
        }

        $face = $faces === '' ? '' : "<style>\n@media screen {\n{$faces}}\n</style>\n";

        return $face.'<!--[if mso]><style>body, table, td, th, p, a, span, h1, h2, h3, li { font-family: '.self::OUTLOOK_BANGLA." !important; }</style><![endif]-->\n";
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
