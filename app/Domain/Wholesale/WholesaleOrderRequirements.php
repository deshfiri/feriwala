<?php

namespace App\Domain\Wholesale;

use App\Domain\Wholesale\Data\WholesaleMinimumRules;
use App\Domain\Wholesale\Data\WholesaleRequirementsCheck;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * Whether a wholesale order meets the minimum order rules (D116): the one
 * place this is worked out, for the cart, the checkout, placing an order,
 * changing one, the admin panel and the app alike.
 *
 *   every product (each variation on its own) at least its minimum pieces
 *   AND
 *   (subtotal at least the minimum amount  OR | AND  pieces at least the minimum)
 *
 * The subtotal is the products' own: their prices after any product discount,
 * never delivery, a payment or COD fee, tax or another charge. A rule switched
 * off is left out; with both order-wide rules off, the order-wide part holds.
 *
 * The same product or variation on two lines is one product here: merged
 * before anything is checked.
 */
class WholesaleOrderRequirements
{
    /**
     * @param  iterable<array{key: string, quantity: int, subtotal: Money, minimum: int}>  $lines  one per product or variation; `minimum` is its own fewest pieces
     */
    public function check(WholesaleMinimumRules $rules, iterable $lines): WholesaleRequirementsCheck
    {
        $merged = [];

        foreach ($lines as $line) {
            $key = $line['key'];

            if (! isset($merged[$key])) {
                $merged[$key] = $line;

                continue;
            }

            $merged[$key]['quantity'] += $line['quantity'];
            $merged[$key]['subtotal'] = $merged[$key]['subtotal']->plus($line['subtotal']);
            $merged[$key]['minimum'] = max($merged[$key]['minimum'], $line['minimum']);
        }

        $subtotal = Money::zero(Currency::BDT);
        $quantity = 0;
        $short = 0;

        foreach ($merged as $line) {
            $subtotal = $subtotal->plus($line['subtotal']);
            $quantity += $line['quantity'];

            if ($line['quantity'] < $line['minimum']) {
                $short++;
            }
        }

        $amountMet = $rules->orderAmount === null || $subtotal->greaterThanOrEqualTo($rules->orderAmount);
        $quantityMet = $rules->orderQuantity === null || $quantity >= $rules->orderQuantity;

        $orderMet = match (true) {
            ! $rules->hasOrderRules() => true,
            $rules->logic === WholesaleMinimumRules::LOGIC_AND => $amountMet && $quantityMet,
            // OR, between the rules that are on.
            default => ($rules->orderAmount !== null && $amountMet) || ($rules->orderQuantity !== null && $quantityMet),
        };

        return new WholesaleRequirementsCheck(
            rules: $rules,
            subtotal: $subtotal,
            quantity: $quantity,
            linesShort: $short,
            amountMet: $amountMet,
            quantityMet: $quantityMet,
            orderMet: $orderMet,
        );
    }
}
