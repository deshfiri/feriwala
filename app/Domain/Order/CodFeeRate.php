<?php

namespace App\Domain\Order;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Support\Money\Money;

/**
 * The COD fee (owner's decision of 2026-12-14), which the Platform fee replaced (D140):
 * what Banij took from a Partner's storefront profit on a cash-on-delivery sale, as a
 * share of the cash the courier collected — the product selling price plus the delivery
 * charge, less any reduction staff recorded (D55). Never on an order paid online.
 *
 * Only an order settled under it still has it, for good and at the rate it was settled at
 * (`partner_storefront_profits.cod_charge_percent`), and so does an exchange of that order.
 */
class CodFeeRate
{
    /** What every profit credited before the rate was kept with it was credited at. */
    public const DEFAULT_PERCENT = '1.00';

    /** The rate an order was settled at, in percent, as an exact decimal string ("1.00"). */
    public function forOrder(Order $order): string
    {
        return PartnerStorefrontProfit::query()->where('order_id', $order->id)->first(['id', 'cod_charge_percent'])->cod_charge_percent
            ?? self::DEFAULT_PERCENT;
    }

    /**
     * The fee on the cash collected, rounded half away from zero to the paisa. Nothing
     * collected, nothing charged.
     */
    public function charge(Money $collected, string $percent): Money
    {
        return $collected->isPositive() ? $collected->percentage($percent) : Money::zero($collected->currency);
    }
}
