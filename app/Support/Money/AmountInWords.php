<?php

namespace App\Support\Money;

/**
 * An amount written out in English words, as an invoice or receipt states it
 * under its figures: "Forty-Nine Thousand Five Hundred Taka Only".
 *
 * Taka is counted the way Bangladesh writes it — thousand, lakh, crore — and
 * the other currencies the international way. Only the words are produced
 * here; the amount is the server's own exact decimal string, never a float.
 */
class AmountInWords
{
    /** @var list<string> */
    protected const ONES = [
        '', 'One', 'Two', 'Three', 'Four', 'Five', 'Six', 'Seven', 'Eight', 'Nine', 'Ten',
        'Eleven', 'Twelve', 'Thirteen', 'Fourteen', 'Fifteen', 'Sixteen', 'Seventeen', 'Eighteen', 'Nineteen',
    ];

    /** @var list<string> */
    protected const TENS = ['', '', 'Twenty', 'Thirty', 'Forty', 'Fifty', 'Sixty', 'Seventy', 'Eighty', 'Ninety'];

    /**
     * The main unit and the hundredth, as the words name them: one entry for
     * every {@see Currency}.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    protected const UNITS = [
        'BDT' => ['Taka', 'Paisa'],
        'USD' => ['Dollars', 'Cents'],
        'EUR' => ['Euros', 'Cents'],
        'GBP' => ['Pounds', 'Pence'],
    ];

    public static function for(Money $money): string
    {
        $code = $money->currency->value;
        [$major, $minor] = self::UNITS[$code];

        $negative = str_starts_with($money->amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($money->amount, '-'), 2), 2, '0');

        $whole = ltrim($whole, '0');
        $paisa = (int) substr(str_pad($fraction, 2, '0'), 0, 2);

        $words = ($whole === '' ? 'Zero' : ($code === 'BDT' ? self::southAsian((int) $whole) : self::international((int) $whole))).' '.$major;

        if ($paisa > 0) {
            $words .= ' and '.self::belowHundred($paisa).' '.$minor;
        }

        return ($negative ? 'Minus ' : '').$words.' Only';
    }

    /**
     * Crore, lakh, thousand, hundred: 1,50,000 is "One Lakh Fifty Thousand".
     */
    protected static function southAsian(int $number): string
    {
        $parts = [];

        foreach ([10_000_000 => 'Crore', 100_000 => 'Lakh', 1_000 => 'Thousand'] as $size => $name) {
            if ($number >= $size) {
                $count = intdiv($number, $size);
                // A count of crores can itself run past a hundred: "Two Hundred Crore".
                $parts[] = ($size === 10_000_000 ? self::southAsian($count) : self::belowThousand($count)).' '.$name;
                $number %= $size;
            }
        }

        if ($number > 0) {
            $parts[] = self::belowThousand($number);
        }

        return implode(' ', $parts);
    }

    protected static function international(int $number): string
    {
        $parts = [];

        foreach ([1_000_000_000_000 => 'Trillion', 1_000_000_000 => 'Billion', 1_000_000 => 'Million', 1_000 => 'Thousand'] as $size => $name) {
            if ($number >= $size) {
                $parts[] = self::belowThousand(intdiv($number, $size) % 1000).' '.$name;
                $number %= $size;
            }
        }

        if ($number > 0) {
            $parts[] = self::belowThousand($number);
        }

        return implode(' ', $parts);
    }

    protected static function belowThousand(int $number): string
    {
        $hundreds = intdiv($number, 100);
        $rest = $number % 100;

        return trim(($hundreds > 0 ? self::ONES[$hundreds].' Hundred ' : '').($rest > 0 ? self::belowHundred($rest) : ''));
    }

    protected static function belowHundred(int $number): string
    {
        if ($number < 20) {
            return self::ONES[$number];
        }

        $unit = $number % 10;

        return self::TENS[intdiv($number, 10)].($unit > 0 ? '-'.self::ONES[$unit] : '');
    }
}
