<?php

namespace App\Support\References;

use Random\RandomException;

/**
 * A vendor's identity number: `BJV` followed by eight digits, such as
 * `BJV48213907` — the vendor's counterpart of a partner's `BJ` number.
 *
 * The digits are random, not sequential, so a number cannot be used to infer how
 * many vendors have joined or to guess a neighbour's. The first digit is never
 * zero, so the digits always read as an eight-digit number. Uniqueness is
 * guaranteed by the unique index on `suppliers.reference`; the model retries.
 */
final class VendorNumber
{
    public const PREFIX = 'BJV';

    public const DIGITS = 8;

    /**
     * @throws RandomException
     */
    public static function generate(): string
    {
        $digits = (string) random_int(1, 9);

        for ($position = 1; $position < self::DIGITS; $position++) {
            $digits .= random_int(0, 9);
        }

        return self::PREFIX.$digits;
    }

    public static function matches(string $value): bool
    {
        return preg_match('/^'.self::PREFIX.'[1-9]\d{'.(self::DIGITS - 1).'}$/', $value) === 1;
    }
}
