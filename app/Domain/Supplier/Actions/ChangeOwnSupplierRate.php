<?php

namespace App\Domain\Supplier\Actions;

use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Support\Money\Money;
use InvalidArgumentException;

/**
 * A vendor setting its own supply price for one of its offers (D131).
 *
 * It takes effect at once, with no staff approval, as a new effective-dated
 * price version written by {@see SetSupplierOfferRates}: history stays
 * append-only and audited, and an order line already allocated keeps the
 * version it was allocated at. Banij's own platform rate (and so the
 * wholesale, partner and retail prices) is carried over untouched. A price
 * above Banij's is allowed; staff see it as below cost when choosing a vendor.
 */
class ChangeOwnSupplierRate
{
    public function __construct(protected SetSupplierOfferRates $rates) {}

    /**
     * @throws InvalidArgumentException
     */
    public function handle(Supplier $supplier, SupplierOffer $offer, Money $rate, ?string $note = null): SupplierOffer
    {
        if ($offer->supplier_id !== $supplier->id) {
            throw new InvalidArgumentException('This product is not yours.');
        }

        if (! $rate->isPositive()) {
            throw new InvalidArgumentException('The supply price must be greater than zero.');
        }

        if ($rate->currency !== $offer->platform_rate->currency) {
            throw new InvalidArgumentException('The supply price must be in the product\'s currency.');
        }

        $note = trim((string) $note);

        return $this->rates->handle($offer, $supplier, $rate, $offer->platform_rate, $note === '' ? 'Set by the vendor.' : $note);
    }
}
