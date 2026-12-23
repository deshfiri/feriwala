<?php

namespace App\Domain\Kyc\Enums;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * What a typed answer is (D106): text, or a date picked from Banij's own
 * calendar. A date is kept as YYYY-MM-DD whichever way it arrived.
 */
enum KycValueFormat: string
{
    case Text = 'text';
    case Date = 'date';

    /**
     * Read a slot definition's format; one written before formats existed is text.
     *
     * @param  array<string, mixed>  $slot
     */
    public static function of(array $slot): self
    {
        return self::tryFrom((string) ($slot['format'] ?? '')) ?? self::Text;
    }

    /**
     * The value as it is stored, or null when it is not a value of this format.
     * A date is accepted as YYYY-MM-DD (what Banij's date box sends) or as
     * DD/MM/YYYY or DD-MM-YYYY (as people type one), between 1900 and 2100.
     */
    public function normalize(string $value): ?string
    {
        if ($this === self::Text) {
            return $value;
        }

        foreach (['!Y-m-d', '!d/m/Y', '!d-m-Y'] as $pattern) {
            try {
                $date = CarbonImmutable::createFromFormat($pattern, $value);
            } catch (Throwable) {
                continue;
            }

            if ($date !== null && $date->format(ltrim($pattern, '!')) === $value && $date->year >= 1900 && $date->year <= 2100) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }
}
