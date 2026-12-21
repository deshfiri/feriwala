<?php

namespace App\Domain\Catalog\Search;

use Normalizer;

/**
 * Words as the product search compares them (D97).
 *
 * People type a product the way they say it: জুতা, juta and joota are one word,
 * and so are shoe and shoes. Everything here is about spelling only; which
 * words *mean* the same is staff's to say ({@see SearchWordGroup}).
 */
final class SearchText
{
    public const MAX_LENGTH = 64;

    /** Said in a search without saying what is looked for. */
    private const SMALL_WORDS = [
        'a', 'an', 'and', 'buy', 'for', 'from', 'in', 'of', 'on', 'or', 'price', 'the', 'to', 'with',
        'ar', 'chai', 'dam', 'daam', 'er', 'jonno', 'jonyo', 'kinbo', 'koto', 'lagbe', 'o', 'r',
        'আর', 'এর', 'এবং', 'ও', 'কত', 'কিনব', 'চাই', 'জন্য', 'দাম', 'লাগবে',
    ];

    private const DIGITS = ['০' => '0', '১' => '1', '২' => '2', '৩' => '3', '৪' => '4', '৫' => '5', '৬' => '6', '৭' => '7', '৮' => '8', '৯' => '9'];

    private const CONSONANTS = [
        'ক' => 'k', 'খ' => 'kh', 'গ' => 'g', 'ঘ' => 'gh', 'ঙ' => 'ng', 'চ' => 'ch', 'ছ' => 'ch', 'জ' => 'j', 'ঝ' => 'jh', 'ঞ' => 'n',
        'ট' => 't', 'ঠ' => 'th', 'ড' => 'd', 'ঢ' => 'dh', 'ণ' => 'n', 'ত' => 't', 'থ' => 'th', 'দ' => 'd', 'ধ' => 'dh', 'ন' => 'n',
        'প' => 'p', 'ফ' => 'f', 'ব' => 'b', 'ভ' => 'bh', 'ম' => 'm', 'য' => 'j', 'র' => 'r', 'ল' => 'l', 'শ' => 'sh', 'ষ' => 'sh',
        'স' => 's', 'হ' => 'h', 'ৎ' => 't',
        // Written as a letter and its mark, as the normal form has them.
        "\u{09A1}\u{09BC}" => 'r', "\u{09A2}\u{09BC}" => 'r', "\u{09AF}\u{09BC}" => 'y',
    ];

    private const VOWELS = [
        'অ' => 'o', 'আ' => 'a', 'ই' => 'i', 'ঈ' => 'i', 'উ' => 'u', 'ঊ' => 'u', 'ঋ' => 'ri', 'এ' => 'e', 'ঐ' => 'oi', 'ও' => 'o', 'ঔ' => 'ou',
        'া' => 'a', 'ি' => 'i', 'ী' => 'i', 'ু' => 'u', 'ূ' => 'u', 'ৃ' => 'ri', 'ে' => 'e', 'ৈ' => 'oi', 'ো' => 'o', 'ৌ' => 'ou',
        'ং' => 'ng', 'ঃ' => '', 'ঁ' => '',
    ];

    /**
     * What was typed, as words to look for, in order: without the small words
     * where something else is left.
     *
     * @return list<string>
     */
    public static function typed(string $text): array
    {
        $words = self::words($text);
        $telling = array_values(array_filter($words, fn (string $word) => ! in_array($word, self::SMALL_WORDS, true)));

        return array_slice($telling === [] ? $words : $telling, 0, 8);
    }

    /**
     * Lower-case words in their singular, split at everything that is not a
     * letter or a number.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $plain = strtr(mb_strtolower(self::normal($text)), self::DIGITS);
        $parts = preg_split('/[^\p{L}\p{M}\p{N}]+/u', $plain, -1, PREG_SPLIT_NO_EMPTY);

        return array_map(self::singular(...), array_map(
            fn (string $word) => mb_substr($word, 0, self::MAX_LENGTH),
            $parts === false ? [] : $parts,
        ));
    }

    /** "Power Bank", "power-bank" and "powerbank" as one word. */
    public static function joined(string $text): string
    {
        return mb_substr(implode('', self::words($text)), 0, self::MAX_LENGTH);
    }

    public static function singular(string $word): string
    {
        if (strlen($word) < 4 || ! ctype_alpha($word)) {
            return $word;
        }

        return match (true) {
            str_ends_with($word, 'ies') && strlen($word) > 4 => substr($word, 0, -3).'y',
            (bool) preg_match('/(?:s|x|z|ch|sh)es$/', $word) => substr($word, 0, -2),
            (bool) preg_match('/[^sui]s$/', $word) => substr($word, 0, -1),
            default => $word,
        };
    }

    /** In Latin letters, the way it is usually typed: ঘড়ি is ghori. */
    public static function latin(string $word): string
    {
        if (preg_match('/\p{Bengali}/u', $word) !== 1) {
            return $word;
        }

        // The mark that makes ড় of ড belongs to its letter; a joined য is not said.
        $letters = preg_split('/(?<!^)(?!$)(?!\x{09BC})/u', str_replace('্য', '', self::normal($word)));
        $letters = $letters === false ? [] : $letters;
        $said = '';

        foreach ($letters as $at => $letter) {
            if (isset(self::CONSONANTS[$letter])) {
                $next = $letters[$at + 1] ?? null;
                $said .= self::CONSONANTS[$letter].($next !== null && isset(self::CONSONANTS[$next]) ? 'o' : '');
            } else {
                $said .= self::VOWELS[$letter] ?? (strlen($letter) === 1 ? $letter : '');
            }
        }

        return $said;
    }

    /**
     * How a word in Latin letters sounds, with what people spell differently
     * made the same: sh and s, ee and i, ph and f, joota and juta.
     */
    public static function sound(string $latin): string
    {
        if (preg_match('/[0-9]/', $latin) === 1) {
            return $latin;
        }

        $said = strlen($latin) > 3 ? (string) preg_replace('/e$/', '', $latin) : $latin;
        $said = strtr($said, [
            'chh' => 'c', 'tch' => 'c', 'ch' => 'c', 'sh' => 's', 'ph' => 'f', 'bh' => 'b', 'gh' => 'g', 'kh' => 'k', 'th' => 't', 'dh' => 'd', 'jh' => 'j',
            'ck' => 'k', 'ce' => 'si', 'ci' => 'si', 'cy' => 'si', 'oo' => 'u', 'ee' => 'i', 'ea' => 'i', 'ou' => 'u',
            'c' => 'k', 'q' => 'k', 'x' => 'ks', 'v' => 'b', 'z' => 'j', 'w' => 'u', 'y' => 'i', 'e' => 'i', 'o' => '',
        ]);

        return (string) preg_replace('/(.)\1+/', '$1', $said);
    }

    /**
     * How many letters apart two words are; two letters the wrong way round is one.
     */
    public static function apart(string $one, string $other): int
    {
        $apart = levenshtein($one, $other);

        if ($apart === 2 && strlen($one) === strlen($other)) {
            $at = strspn($one ^ $other, "\0");

            if (substr($one, $at, 2) === strrev(substr($other, $at, 2)) && substr($one, $at + 2) === substr($other, $at + 2)) {
                return 1;
            }
        }

        return $apart;
    }

    private static function normal(string $text): string
    {
        $normal = Normalizer::normalize($text, Normalizer::FORM_KC);

        return $normal === false ? mb_scrub($text) : $normal;
    }
}
