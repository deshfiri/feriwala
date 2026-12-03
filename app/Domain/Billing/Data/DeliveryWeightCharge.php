<?php

namespace App\Domain\Billing\Data;

use App\Support\Money\Money;

/**
 * What a heavy order adds to its delivery charge (D46): the kilograms past the
 * weight the zone's charge already covers, each at the zone's rate.
 */
readonly class DeliveryWeightCharge
{
    public function __construct(
        /** The whole order: every product's weight times its quantity. */
        public int $weightGrams,
        /** What the zone's own charge covers. */
        public int $includedGrams,
        /** Kilograms past that; a started kilogram counts whole. */
        public int $extraKg,
        public Money $perKg,
        public Money $amount,
    ) {}
}
