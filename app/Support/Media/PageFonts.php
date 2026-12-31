<?php

namespace App\Support\Media;

use App\Http\Controllers\EmailFontController;

/**
 * The two typefaces of every page (D132), Poppins for English and Li Ador
 * Noirrit for Bangla, and when a page asks for their files (D142).
 *
 * On a first visit the page is drawn first and its fonts come after it. Asked
 * for in the page's head, as they were, they shared a slow phone's line with
 * what draws the page: two seconds of its blank screen. Until they arrive the
 * text is in a face the device already has, made the same size
 * (resources/css/app.css).
 *
 * A browser that holds them says so with a cookie it writes itself
 * (resources/js/lib/page-fonts.ts). Its pages ask for them in the head: they
 * come from its own cache, and the text is right from the start.
 *
 * Declared in the page rather than in app.css, because a font address inside the
 * stylesheet is looked for on the Vite dev server, which does not serve
 * `public/`. A face whose file is missing is left out, and the list in app.css
 * simply moves on.
 */
final class PageFonts
{
    /** Written by the browser once it holds the fonts every page uses. */
    public const string KEPT_COOKIE = 'banij_fonts';

    /** Poppins: English and digits, whatever the language. An email's too (MailFonts). */
    public const string LATIN = 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD';

    /**
     * Li Ador Noirrit: the Bengali block, plus the danda, the joiners conjuncts
     * need and the dotted circle. The ৳ of every amount is in it.
     */
    private const string BANGLA = 'U+0964-0965, U+0980-09FF, U+200C-200D, U+25CC';

    /** Poppins's weights, and whether nearly every page uses it. */
    private const array POPPINS = [400 => true, 500 => true, 600 => true, 700 => false];

    /**
     * Li Ador Noirrit's files (Lipighor Font Foundry, lipighor.com/EULA.html).
     * Each covers a range of weights, so no browser ever fakes a bold or a
     * medium of its own.
     */
    private const array LI_ADOR = [
        'Regular' => ['weights' => '100 500', 'everywhere' => true],
        'SemiBold' => ['weights' => '501 650', 'everywhere' => true],
        'Bold' => ['weights' => '651 900', 'everywhere' => false],
    ];

    /**
     * Every face, as the page declares it.
     *
     * An error page and the maintenance page take the files alone: the web
     * server sends those whatever has failed, and while the app is closed.
     *
     * @return list<array{family: string, url: string, format: string, type: string, weights: string, range: string, everywhere: bool}>
     */
    public static function faces(bool $filesOnly = false): array
    {
        $faces = [];

        foreach (self::POPPINS as $weight => $everywhere) {
            if (is_file(public_path("fonts/poppins-{$weight}.woff2"))) {
                $faces[] = [
                    'family' => 'Poppins',
                    'url' => asset("fonts/poppins-{$weight}.woff2"),
                    'format' => 'woff2',
                    'type' => 'font/woff2',
                    'weights' => (string) $weight,
                    'range' => self::LATIN,
                    'everywhere' => $everywhere,
                ];
            }
        }

        foreach (self::LI_ADOR as $style => $face) {
            if (is_file(public_path("fonts/Li Ador Noirrit {$style}.ttf"))) {
                $faces[] = [
                    'family' => 'Li Ador Noirrit',
                    // Half the size of the web server's own copy, which goes
                    // out unpacked ({@see EmailFontController}).
                    'url' => $filesOnly
                        ? asset('fonts/'.rawurlencode("Li Ador Noirrit {$style}.ttf"))
                        : route('email-fonts.show', strtolower($style)),
                    'format' => 'truetype',
                    'type' => 'font/ttf',
                    'weights' => $face['weights'],
                    'range' => self::BANGLA,
                    'everywhere' => $face['everywhere'],
                ];
            }
        }

        return $faces;
    }

    /**
     * What the page asks for in its head: nothing on a first visit, and what
     * nearly every page uses once the browser holds it.
     *
     * @return list<array{family: string, url: string, format: string, type: string, weights: string, range: string, everywhere: bool}>
     */
    public static function askedForEarly(): array
    {
        if (request()->cookie(self::KEPT_COOKIE) !== 'kept') {
            return [];
        }

        return array_values(array_filter(self::faces(), fn (array $face): bool => $face['everywhere']));
    }
}
