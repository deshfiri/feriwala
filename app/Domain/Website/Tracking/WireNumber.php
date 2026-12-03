<?php

namespace App\Domain\Website\Tracking;

/**
 * Money as an advertising platform's JSON wants it — a JSON number — made
 * from Banij's exact decimal text and nothing else.
 *
 * Inside Banij money never becomes a float (MoneySourceGuardTest). Meta's
 * Conversions API, TikTok's Events API and GA4 Measurement Protocol take
 * `value` and `price` as JSON numbers, so the one conversion happens here, at
 * the edge, from a validated decimal string: the number written into the JSON
 * has exactly the digits of the decimal. Nothing is added up or rounded with
 * it afterwards.
 */
final class WireNumber
{
    /** The JSON number for a decimal string, or null for anything that is not one. */
    public static function of(?string $decimal): int|float|null
    {
        if ($decimal === null || preg_match('/^-?\d{1,15}(?:\.\d{1,6})?$/', trim($decimal)) !== 1) {
            return null;
        }

        /** @var int|float $number */
        $number = json_decode(trim($decimal), false, 1, JSON_THROW_ON_ERROR);

        return $number;
    }

    /**
     * A price a browser sent (a JSON number or a numeric string), as a two-place
     * decimal string — rounded half away from zero — or null when it is not a number.
     */
    public static function decimal(mixed $value): ?string
    {
        $text = is_int($value) || is_float($value) ? json_encode($value) : (is_string($value) ? trim($value) : null);

        if (! is_string($text) || ! is_numeric($text) || preg_match('/^-?\d{1,15}(?:\.\d+)?$/', $text) !== 1) {
            return null;
        }

        $half = str_starts_with($text, '-') ? '-0.005' : '0.005';

        return bcadd(bcadd($text, $half, 6), '0', 2);
    }
}
