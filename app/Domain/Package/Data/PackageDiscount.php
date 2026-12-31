<?php

namespace App\Domain\Package\Data;

use App\Support\Money\Money;
use RoundingMode;

/**
 * What comes off a package in one kind of purchase (D156): a percentage or an
 * amount in Taka, never both.
 */
final readonly class PackageDiscount
{
    private function __construct(
        /** "12.5" is 12.5%; null when it is an amount. */
        public ?string $percent,
        /** Null when it is a percentage. */
        public ?Money $amount,
    ) {}

    /** Null when nothing comes off at all. */
    public static function of(?string $percent, ?Money $amount): ?self
    {
        return $percent === null && $amount === null ? null : new self($percent, $percent === null ? $amount : null);
    }

    /**
     * What `$regular` comes to with this off, or null when that is no discount:
     * nothing off, or nothing left to pay.
     *
     * A percentage is taken off rounded up to the last paisa, so "33% off"
     * never comes out as 32.99%, and a badge is never below what was typed.
     */
    public function priceAfter(Money $regular): ?Money
    {
        $off = $this->percent === null ? $this->amount : $regular->percentage($this->percent, RoundingMode::AwayFromZero);

        return $off !== null && $off->currency === $regular->currency && $off->isPositive() && $off->lessThan($regular)
            ? $regular->minus($off)
            : null;
    }
}
