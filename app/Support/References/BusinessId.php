<?php

namespace App\Support\References;

use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The one business ID a partner or a vendor is known by (D101):
 * `BNJ-P-1226-000001` for a partner, `BNJ-V-1226-000001` for a vendor.
 *
 * `BNJ`, a letter for which it is, the month and year the account registered
 * (MMYY, Bangladesh time), and a running serial of its own for partners and for
 * vendors. The serial never starts again, not with a new month nor a new year;
 * past 999999 it simply grows a digit.
 */
final class BusinessId
{
    public const PARTNER = 'partner';

    public const VENDOR = 'vendor';

    public const PREFIX = 'BNJ';

    public const SERIAL_DIGITS = 6;

    /** @var array<string, string> */
    private const LETTERS = [self::PARTNER => 'P', self::VENDOR => 'V'];

    public static function make(string $kind, CarbonInterface $registered, int $serial): string
    {
        if ($serial < 1) {
            throw new InvalidArgumentException('A serial starts at 1.');
        }

        return sprintf(
            '%s-%s-%s-%0'.self::SERIAL_DIGITS.'d',
            self::PREFIX,
            self::letter($kind),
            $registered->copy()->setTimezone((string) config('app.timezone'))->format('my'),
            $serial,
        );
    }

    public static function matches(string $kind, ?string $value): bool
    {
        return $value !== null && preg_match('/^'.self::PREFIX.'-'.self::letter($kind).'-(0[1-9]|1[0-2])\d{2}-\d{'.self::SERIAL_DIGITS.',}$/', $value) === 1;
    }

    /** The running serial in an ID of this kind, or null when it is not one. */
    public static function serial(string $kind, ?string $value): ?int
    {
        return self::matches($kind, $value) ? (int) substr((string) $value, strrpos((string) $value, '-') + 1) : null;
    }

    /** @return list<string> */
    public static function kinds(): array
    {
        return array_keys(self::LETTERS);
    }

    private static function letter(string $kind): string
    {
        return self::LETTERS[$kind] ?? throw new InvalidArgumentException("Not a kind of business ID: {$kind}");
    }
}
