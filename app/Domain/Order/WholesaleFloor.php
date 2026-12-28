<?php

namespace App\Domain\Order;

use App\Domain\Catalog\Models\Product;
use App\Domain\Tax\TaxEngine;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * The least one unit can sell for without going under its wholesale price
 * (D144). Tax inside a price is not the Partner's to keep, so where a product's
 * prices include it the least is the wholesale price with that tax on top.
 *
 * One answer for the price an unlisted product is offered at and for how low a
 * promotion may go, and the same line {@see PartnerMargin} draws on an order.
 */
class WholesaleFloor
{
    /** Units priced together, so that rounding one unit's tax does not decide it. */
    private const int SAMPLE = 1000;

    /** Far more than the few steps any rate needs. */
    private const int STEPS = 60;

    public function __construct(
        protected TaxEngine $tax,
    ) {}

    public function leastPrice(Product $product, Money $wholesale, ?CarbonImmutable $at = null): Money
    {
        if (! $wholesale->isPositive() || ! $this->tax->isInAnyPrice($at)) {
            return $wholesale;
        }

        $categories = array_values(array_filter([$product->category->slug, $product->category->parent?->slug]));
        $needed = $wholesale->multipliedBy(self::SAMPLE);
        $paisa = Money::fromDecimal($wholesale->currency->smallestUnit(), $wholesale->currency);
        $price = $wholesale;

        for ($step = 0; $step < self::STEPS; $step++) {
            $gross = $price->multipliedBy(self::SAMPLE);
            $charge = $this->tax->chargeGoods($gross, $product->sku, $categories, at: $at);
            $kept = $charge->mode->isInclusive() ? $charge->net : $gross;

            if (! $kept->lessThan($needed)) {
                break;
            }

            // Never past the answer: what is still missing, tax aside.
            $missing = $needed->minus($kept)->dividedBy(self::SAMPLE);
            $price = $price->plus($missing->lessThan($paisa) ? $paisa : $missing);
        }

        return $price;
    }
}
