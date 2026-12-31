<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Data\DeliveryWeightCharge;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Catalog\Data\ProductLogistics;
use App\Domain\Settings\SettingsRepository;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * The extra delivery charge per kilogram on a heavy order, a customer's (D46)
 * or a wholesale one (D160).
 *
 * The zone's charge covers the first kilograms; every kilogram started past
 * them adds that zone's rate. All of it is staff's to set under Admin →
 * Delivery settings, and a zone with no rate adds nothing.
 */
class DeliveryWeightSettings
{
    public const INCLUDED_GRAMS = 'delivery.customer.included_grams';

    public const DEFAULT_ITEM_GRAMS = 'delivery.customer.default_item_grams';

    public const PER_KG_PREFIX = 'delivery.customer.extra_per_kg.';

    /** Until staff say otherwise the charge covers a kilogram. */
    public const DEFAULT_INCLUDED_GRAMS = 1000;

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    /** The weight a zone's charge covers. */
    public function includedGrams(): int
    {
        $value = $this->settings->get(self::INCLUDED_GRAMS);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : self::DEFAULT_INCLUDED_GRAMS;
    }

    /** What one piece of a product with no weight recorded is taken to weigh. */
    public function defaultItemGrams(): int
    {
        $value = $this->settings->get(self::DEFAULT_ITEM_GRAMS);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : 0;
    }

    /**
     * What this many pieces of a product weigh: its own weight, or what staff
     * set for a product with none recorded.
     */
    public function gramsOf(ProductLogistics $logistics, int $quantity): int
    {
        return $quantity * max(0, $logistics->unitWeightGrams() ?? $this->defaultItemGrams());
    }

    public function perKg(DeliveryArea $zone, Currency $currency): Money
    {
        $value = $this->settings->get(self::perKgKey($zone));

        return $value instanceof Money && $value->currency === $currency ? $value : Money::zero($currency);
    }

    public static function perKgKey(DeliveryArea $zone): string
    {
        return self::PER_KG_PREFIX.$zone->value;
    }

    /**
     * What an order of this weight adds in a zone; zero while the zone has no rate.
     */
    public function charge(DeliveryArea $zone, int $weightGrams, Currency $currency): DeliveryWeightCharge
    {
        $included = $this->includedGrams();
        $perKg = $this->perKg($zone, $currency);
        $over = max(0, $weightGrams - $included);
        // Whole kilograms, the last one counted even when only started. Integer
        // arithmetic throughout: no weight is ever a float.
        $extraKg = $perKg->isPositive() ? intdiv($over + 999, 1000) : 0;

        return new DeliveryWeightCharge($weightGrams, $included, $extraKg, $perKg, $perKg->multipliedBy($extraKg));
    }
}
