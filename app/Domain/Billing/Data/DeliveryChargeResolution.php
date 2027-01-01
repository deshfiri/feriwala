<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Location\Models\BdLocation;
use App\Support\Money\Money;

/**
 * The delivery charge for one order (D37, D46, D160), and how it was
 * reached: the zone its address is in, the rule that priced the zone, and what
 * the order's weight added.
 */
readonly class DeliveryChargeResolution
{
    /** What is paid: the zone's charge and the weight's. */
    public Money $amount;

    /** The zone. */
    public DeliveryArea $area;

    public BdLocation $district;

    public function __construct(
        public Money $base,
        public DeliveryWeightCharge $weight,
        public DeliveryPlace $place,
        public FeeRule $rule,
    ) {
        $this->amount = $base->plus($weight->amount);
        $this->area = $place->zone;
        $this->district = $place->district;
    }

    /** Nothing to pay, on purpose: shown as "Free delivery". */
    public function isFree(): bool
    {
        return $this->amount->isZero();
    }

    /**
     * What a heavy order adds, for a screen to say; null when it adds nothing.
     *
     * @return array{grams: int, included_grams: int, extra_kg: int, per_kg: array<string, mixed>, charge: array<string, mixed>}|null
     */
    public function weightSummary(): ?array
    {
        return $this->weight->extraKg === 0 ? null : [
            'grams' => $this->weight->weightGrams,
            'included_grams' => $this->weight->includedGrams,
            'extra_kg' => $this->weight->extraKg,
            'per_kg' => $this->weight->perKg->jsonSerialize(),
            'charge' => $this->weight->amount->jsonSerialize(),
        ];
    }

    /**
     * How the charge was made up, as an order keeps it for good.
     *
     * @return array<string, mixed>
     */
    public function breakdown(): array
    {
        return [
            'zone' => $this->area->value,
            'district' => $this->district->name_en,
            'area' => $this->place->area === null ? null : ['id' => $this->place->area->area_key, 'name' => $this->place->area->name_en],
            'base' => $this->base->toDecimal(),
            'weight_grams' => $this->weight->weightGrams,
            'included_grams' => $this->weight->includedGrams,
            'extra_kg' => $this->weight->extraKg,
            'per_kg' => $this->weight->perKg->toDecimal(),
            'weight_charge' => $this->weight->amount->toDecimal(),
        ];
    }
}
