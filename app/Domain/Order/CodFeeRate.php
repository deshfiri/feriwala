<?php

namespace App\Domain\Order;

use App\Domain\Billing\DeliveryChargeSettings;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Support\Money\Money;

/**
 * The COD fee (owner's decision of 2026-12-14): Banij's cash-on-delivery fee,
 * what Banij takes from a Partner's storefront profit on every cash-on-delivery
 * sale, as a share of the cash the courier collects — the product selling
 * price plus the delivery charge, less any reduction staff recorded (D55).
 * Never on an order paid online, which carries the payment gateway fee
 * instead (D54).
 *
 * Its rate is the one setting in Admin → Delivery settings that used to be
 * called the delivery success fee ({@see DeliveryChargeSettings::deliverySuccessFeePercent()},
 * 1% by default): the same rate is charged to the vendor on their gross
 * payable for the line when delivery is confirmed. Until this decision the
 * Partner's side was a fixed 1%.
 *
 * A profit not yet credited is worked out at the current rate. One already
 * credited keeps the rate it was credited at
 * (`partner_storefront_profits.cod_charge_percent`), so a later change never
 * rewrites what a Partner was paid ({@see forProfit()}).
 *
 * Anything else that takes the fee on a cash-on-delivery collection, such as
 * a COD exchange, asks here: {@see percent()} and {@see charge()}.
 */
class CodFeeRate
{
    /**
     * The rate every profit credited before the rate became a setting was
     * credited at, and the rate used when the setting cannot be read.
     */
    public const DEFAULT_PERCENT = '1.00';

    /** The highest rate the setting allows (Admin → Delivery settings). */
    public const MAX_PERCENT = '100';

    public function __construct(protected DeliveryChargeSettings $settings) {}

    /** The current rate, in percent, as an exact decimal string ("1.00"). */
    public function percent(): string
    {
        return self::normalise($this->settings->deliverySuccessFeePercent()) ?? self::DEFAULT_PERCENT;
    }

    /**
     * The fee on the cash collected, at `$percent` (the current rate unless
     * given), rounded half away from zero to the paisa. Nothing collected,
     * nothing charged.
     */
    public function charge(Money $collected, ?string $percent = null): Money
    {
        if (! $collected->isPositive()) {
            return Money::zero($collected->currency);
        }

        return $collected->percentage(self::normalise($percent) ?? $this->percent());
    }

    /**
     * The rate a Storefront profit is worked out at: the one it was credited
     * at once it is settled — 1% for a profit credited before the rate was
     * stored with it — and the current rate until then, or when there is no
     * profit yet.
     */
    public function forProfit(?PartnerStorefrontProfit $profit): string
    {
        if ($profit === null || $profit->status->isUnsettled()) {
            return $this->percent();
        }

        return self::normalise($profit->cod_charge_percent) ?? self::DEFAULT_PERCENT;
    }

    /**
     * A rate as two-decimal exact text, or null when it is not a rate from 0
     * to 100. Never a float: it is about to multiply a Money amount.
     */
    public static function normalise(mixed $percent): ?string
    {
        if (! is_string($percent) || ! is_numeric($percent) || preg_match('/^\+?\d*\.?\d*$/', $percent) !== 1) {
            return null;
        }

        $percent = bcadd($percent, '0', 2);

        return bccomp($percent, '0', 2) >= 0 && bccomp($percent, self::MAX_PERCENT, 2) <= 0 ? $percent : null;
    }
}
