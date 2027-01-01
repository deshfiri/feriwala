<?php

namespace App\Domain\Wholesale\Queries;

use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\DeliveryWeightSettings;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Billing\OrderDeliveryCharges;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Wholesale\Data\CartLineQuote;
use App\Support\Money\Currency;
use Carbon\CarbonImmutable;

/**
 * What delivering a wholesale purchase costs (D160): the zone the delivery
 * address is in and what the whole order weighs, at the same rates as a
 * customer order ({@see OrderDeliveryCharges}) except where wholesale has its own
 * (D166), and refused in the same cases.
 */
class WholesaleDeliveryCharge
{
    public function __construct(
        protected OrderDeliveryCharges $charges,
        protected DeliveryWeightSettings $weights,
        protected AddressDirectory $directory,
    ) {}

    /**
     * @param  list<CartLineQuote>  $lines  the lines that are bought
     *
     * @throws DeliveryChargeRefused
     */
    public function forAddress(UserAddress $address, array $lines, Currency $currency, ?CarbonImmutable $at = null): DeliveryChargeResolution
    {
        $grams = 0;

        foreach ($lines as $line) {
            $item = $line->item;
            $grams += $this->weights->gramsOf(($item->variant ?? $item->product)->logistics(), $item->quantity);
        }

        return $this->charges->forLocation($this->placeOf($address), $currency, $at, $grams, wholesale: true);
    }

    /**
     * The area the address was chosen by. One kept from before addresses
     * carried their area, or typed in the mobile app, only names its places:
     * those are looked up in the address list, whole names only, and with no
     * area among them the district's own zone counts.
     */
    protected function placeOf(UserAddress $address): BdLocation|AddressArea|null
    {
        if ($address->area_id !== null && $address->area_id !== '') {
            return $this->directory->find($address->area_id);
        }

        $words = fn (?string ...$names): array => array_values(array_filter(
            $names,
            fn (?string $name): bool => $name !== null && trim($name) !== '',
        ));

        $named = $this->directory->named(
            $words($address->district, $address->city),
            $words($address->area, $address->city),
        );

        return $named === null ? null : ($named[1] ?? $named[0]->district);
    }
}
