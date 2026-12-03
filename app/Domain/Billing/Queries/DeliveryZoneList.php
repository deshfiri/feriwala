<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\FeeRuleResolver;
use App\Support\Money\Currency;

/**
 * The delivery zones as a storefront reads them (D46): each one's name and
 * charge, and what a heavy order adds. `version` changes whenever any of it
 * does. A zone with no charge takes no orders until it has one.
 */
class DeliveryZoneList
{
    public function __construct(
        protected FeeRuleResolver $rules,
        protected DeliveryWeightSettings $weights,
    ) {}

    /**
     * @return array{version: string, included_grams: int, zones: list<array<string, mixed>>}
     */
    public function all(): array
    {
        $zones = [];

        foreach (DeliveryArea::cases() as $zone) {
            $rule = $this->rules->ruleFor($zone->feeType(), null);
            $perKg = $this->weights->perKg($zone, $rule->amount->currency ?? Currency::base());

            $zones[] = [
                'code' => $zone->value,
                'name' => [
                    'en' => (string) __('status.delivery_area.'.$zone->value, [], 'en'),
                    'bn' => (string) __('status.delivery_area.'.$zone->value, [], 'bn'),
                ],
                'charge' => $rule?->amount->jsonSerialize(),
                'is_free' => $rule?->amount->isZero() ?? false,
                'extra_per_kg' => $perKg->isPositive() ? $perKg->jsonSerialize() : null,
            ];
        }

        $included = $this->weights->includedGrams();

        return [
            'version' => substr(hash('sha256', json_encode([$zones, $included], JSON_THROW_ON_ERROR)), 0, 16),
            'included_grams' => $included,
            'zones' => $zones,
        ];
    }
}
