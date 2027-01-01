<?php

namespace App\Domain\Billing;

use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\Data\DeliveryPlace;
use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\Models\FeeRule;
use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * The delivery charge (D37, D46): one charge per order, by the zone its
 * address is in — Inside Dhaka, Sub-Dhaka or Outside Dhaka — the same for every
 * Partner, plus the zone's extra charge per kilogram on a heavy order. A
 * wholesale purchase pays the same rates (D160), except where staff gave
 * wholesale its own (D166).
 *
 *   1. The address's chosen place is an area of a district (the address list),
 *      or a place of the older division → district → upazila list. Either is
 *      resolved to its **district**; without one the address cannot be priced
 *      and is refused.
 *   2. The zone is what staff set: the area's own, else its district's. An
 *      older place goes by the area that stands for it.
 *   3. The zone's global fee rule prices it. No rule: refused ("Delivery charge
 *      is not configured"), never charged as zero. A rule set to zero is free
 *      delivery on purpose.
 *   4. Weight past what the charge covers adds the zone's rate per kilogram
 *      ({@see DeliveryWeightSettings}); none by default.
 *
 * Never from a postcode, a client flag or courier price.
 */
class OrderDeliveryCharges
{
    /** What the readiness check and the admin screen say while a rate is missing. */
    public const NOT_CONFIGURED_MESSAGE = 'Delivery charge is not configured. Set the Inside Dhaka, Sub-Dhaka and Outside Dhaka delivery charges before customers and wholesale buyers can check out.';

    /** How far up the hierarchy a location may sit below its district (union → upazila → district). */
    protected const MAX_DEPTH = 4;

    public function __construct(
        protected FeeRuleResolver $rules,
        protected DeliveryWeightSettings $weights,
    ) {}

    /**
     * @param  int  $weightGrams  what the whole order weighs
     * @param  bool  $wholesale  at wholesale's own rates, where it has them (D166)
     *
     * @throws DeliveryChargeRefused
     */
    public function forLocation(BdLocation|AddressArea|null $location, Currency $currency, ?CarbonImmutable $at = null, int $weightGrams = 0, bool $wholesale = false): DeliveryChargeResolution
    {
        $place = $this->placeOf($location) ?? throw DeliveryChargeRefused::addressUnresolved();
        $at ??= CarbonImmutable::now();
        $rule = ($wholesale ? $this->rules->ruleFor($place->zone->wholesaleFeeType(), null, $at) : null)
            ?? $this->rules->ruleFor($place->zone->feeType(), null, $at);

        if ($rule === null) {
            throw DeliveryChargeRefused::notConfigured();
        }

        if ($rule->amount->currency !== $currency) {
            // Never converted at a rate nobody agreed (D4): not configured for this currency.
            Log::warning('Customer delivery charge rule is priced in another currency.', [
                'fee_rule' => $rule->public_id,
                'rule_currency' => $rule->amount->currency->value,
                'currency' => $currency->value,
            ]);

            throw DeliveryChargeRefused::notConfigured();
        }

        return new DeliveryChargeResolution(
            base: $rule->amount,
            weight: $this->weights->charge($place->zone, $weightGrams, $currency, $wholesale),
            place: $place,
            rule: $rule,
        );
    }

    /**
     * The charge for one delivery to a zone already known — the zone an order
     * was placed to, for its exchange's new delivery (D35, D46). The same rule,
     * the same refusal when it is not set: never charged as zero by accident.
     *
     * @throws DeliveryChargeRefused
     */
    public function forZone(DeliveryArea $zone, Currency $currency, ?CarbonImmutable $at = null, int $weightGrams = 0): Money
    {
        $rule = $this->rules->ruleFor($zone->feeType(), null, $at ?? CarbonImmutable::now());

        if ($rule === null || $rule->amount->currency !== $currency) {
            throw DeliveryChargeRefused::notConfigured();
        }

        return $rule->amount->plus($this->weights->charge($zone, $weightGrams, $currency)->amount);
    }

    /**
     * The district, area and zone a place resolves to, or null when it has no
     * active district.
     */
    public function placeOf(BdLocation|AddressArea|null $location): ?DeliveryPlace
    {
        if ($location instanceof AddressArea) {
            $district = $location->is_active ? $this->districtOf($location->district) : null;

            return $district === null ? null : new DeliveryPlace($district, $location, $location->zone ?? $this->zoneOfDistrict($district));
        }

        $district = $this->districtOf($location);

        if ($district === null) {
            return null;
        }

        $area = $this->areaStandingFor($location);

        return new DeliveryPlace($district, $area, $area->zone ?? $this->zoneOfDistrict($district));
    }

    /**
     * The zone of a district named in text, as an address saved before areas
     * names it: its English or Bangla name, or an older spelling ("Barisal",
     * "Chittagong"), case and spacing aside. Null when no active district of
     * the address list goes by that name.
     */
    public function zoneOfDistrictNamed(?string $name): ?DeliveryArea
    {
        $wanted = $this->comparable($name);

        if ($wanted === '') {
            return null;
        }

        $district = AddressDistrict::query()
            ->where('is_active', true)
            ->get()
            ->first(fn (AddressDistrict $row): bool => in_array(
                $wanted,
                array_map($this->comparable(...), [$row->name_en, $row->name_bn, ...$row->aliases]),
                true,
            ));

        return $district?->zone;
    }

    protected function comparable(?string $name): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }

    /** The zone a district's areas follow. */
    public function zoneOfDistrict(BdLocation $district): DeliveryArea
    {
        return AddressDistrict::query()->where('district_id', $district->id)->first()->zone ?? DeliveryArea::unclassified();
    }

    /**
     * The area of the address list that means the same place as one of the
     * older list: the upazila itself, or the one a union is in.
     */
    protected function areaStandingFor(?BdLocation $location): ?AddressArea
    {
        $upazila = $location?->type === BdLocationType::Union ? $location->parentLocation : $location;

        return $upazila?->type === BdLocationType::Upazila
            ? AddressArea::query()->where('upazila_id', $upazila->id)->where('district_id', $upazila->parent_id)->first()
            : null;
    }

    /**
     * The active district a location sits in, or null when it has none: a
     * division (above any district), an inactive or unknown place, or a broken
     * chain.
     */
    public function districtOf(?BdLocation $location): ?BdLocation
    {
        for ($depth = 0; $location !== null && $depth < self::MAX_DEPTH; $depth++) {
            if (! $location->is_active || $location->type === BdLocationType::Division) {
                return null;
            }

            if ($location->type === BdLocationType::District) {
                return $location;
            }

            $location = $location->parentLocation;
        }

        return null;
    }

    /**
     * The zones with no rate in force: customers cannot check out to them.
     * Empty means customer checkout is ready (the readiness check).
     *
     * @return list<DeliveryArea>
     */
    public function missingRates(?CarbonImmutable $at = null): array
    {
        $missing = [];

        foreach (DeliveryArea::cases() as $area) {
            if (! $this->rules->ruleFor($area->feeType(), null, $at) instanceof FeeRule) {
                $missing[] = $area;
            }
        }

        return $missing;
    }

    /**
     * The tax scope a customer delivery charge is taxed under, whichever zone:
     * the delivery tax rules a deployment already has keep applying.
     */
    public static function taxScopeValue(): string
    {
        return FeeType::WebsiteDelivery->value;
    }
}
