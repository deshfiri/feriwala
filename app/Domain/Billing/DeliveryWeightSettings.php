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
 * Delivery settings, and a zone with no rate adds nothing. Wholesale goes by
 * the same figures, each one until staff give wholesale its own (D166). What a
 * product weighs is the same for both.
 */
class DeliveryWeightSettings
{
    public const INCLUDED_GRAMS = 'delivery.customer.included_grams';

    public const DEFAULT_ITEM_GRAMS = 'delivery.customer.default_item_grams';

    public const PER_KG_PREFIX = 'delivery.customer.extra_per_kg.';

    public const WHOLESALE_INCLUDED_GRAMS = 'delivery.wholesale.included_grams';

    public const WHOLESALE_PER_KG_PREFIX = 'delivery.wholesale.extra_per_kg.';

    /** Until staff say otherwise the charge covers a kilogram. */
    public const DEFAULT_INCLUDED_GRAMS = 1000;

    public function __construct(
        protected SettingsRepository $settings,
    ) {}

    /** The weight a zone's charge covers. */
    public function includedGrams(bool $wholesale = false): int
    {
        $own = $wholesale ? $this->wholesaleIncludedGrams() : null;

        if ($own !== null) {
            return $own;
        }

        $value = $this->settings->get(self::INCLUDED_GRAMS);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : self::DEFAULT_INCLUDED_GRAMS;
    }

    /** The weight wholesale's charge covers, where it is its own; null while it is the normal one. */
    public function wholesaleIncludedGrams(): ?int
    {
        $value = $this->settings->get(self::WHOLESALE_INCLUDED_GRAMS);

        return is_numeric($value) && (int) $value >= 0 ? (int) $value : null;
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

    public function perKg(DeliveryArea $zone, Currency $currency, bool $wholesale = false): Money
    {
        $own = $wholesale ? $this->wholesalePerKg($zone, $currency) : null;

        if ($own !== null) {
            return $own;
        }

        $value = $this->settings->get(self::perKgKey($zone));

        return $value instanceof Money && $value->currency === $currency ? $value : Money::zero($currency);
    }

    /** Wholesale's own rate in a zone, zero included; null while it is the normal one. */
    public function wholesalePerKg(DeliveryArea $zone, Currency $currency): ?Money
    {
        $value = $this->settings->get(self::wholesalePerKgKey($zone));

        return $value instanceof Money && $value->currency === $currency ? $value : null;
    }

    public static function perKgKey(DeliveryArea $zone): string
    {
        return self::PER_KG_PREFIX.$zone->value;
    }

    public static function wholesalePerKgKey(DeliveryArea $zone): string
    {
        return self::WHOLESALE_PER_KG_PREFIX.$zone->value;
    }

    /**
     * What an order of this weight adds in a zone; zero while the zone has no rate.
     */
    public function charge(DeliveryArea $zone, int $weightGrams, Currency $currency, bool $wholesale = false): DeliveryWeightCharge
    {
        return DeliveryWeightCharge::of($weightGrams, $this->includedGrams($wholesale), $this->perKg($zone, $currency, $wholesale));
    }
}
