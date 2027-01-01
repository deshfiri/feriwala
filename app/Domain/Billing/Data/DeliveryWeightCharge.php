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

    /**
     * Whole kilograms past what is covered, the last one counted even when only
     * started. Integer arithmetic throughout: no weight is ever a float.
     */
    public static function of(int $weightGrams, int $includedGrams, Money $perKg): self
    {
        $over = max(0, $weightGrams - $includedGrams);
        $extraKg = $perKg->isPositive() ? intdiv($over + 999, 1000) : 0;

        return new self($weightGrams, $includedGrams, $extraKg, $perKg, $perKg->multipliedBy($extraKg));
    }

    /**
     * Its part of what an order keeps about its delivery charge.
     *
     * @return array{weight_grams: int, included_grams: int, extra_kg: int, per_kg: string, weight_charge: string}
     */
    public function toBreakdown(): array
    {
        return [
            'weight_grams' => $this->weightGrams,
            'included_grams' => $this->includedGrams,
            'extra_kg' => $this->extraKg,
            'per_kg' => $this->perKg->toDecimal(),
            'weight_charge' => $this->amount->toDecimal(),
        ];
    }
}
