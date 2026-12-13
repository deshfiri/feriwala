<?php

namespace App\Domain\Order\Queries;

use App\Domain\Order\Models\Order;
use App\Domain\Order\ReturnChargeRate;
use App\Support\Money\Money;
use RoundingMode;

/**
 * What a return costs, worked out from the order's own immutable snapshot (D35).
 *
 * **The original delivery charge is history.** It is the delivery figure the
 * order was placed with — a locked column, so no later setting can change what
 * the original delivery cost — and it is never charged again: whatever was
 * collected for it stays collected, and a return or an exchange adds only its
 * own new costs.
 *
 * The return charge is a share of that figure: half by default, set in Admin →
 * Settings (D55). Exact, in flat Taka: the product is
 * taken with bcmath and rounded **half away from zero** to the poisha, stated
 * here rather than left to a default, so ৳75.00 gives ৳37.50 and a single
 * poisha gives a single poisha. A free delivery has no return charge to levy.
 */
class ReturnChargeCalculator
{
    /** The default share of the original delivery charge, as a percentage. */
    public const RETURN_CHARGE_PERCENT = '50';

    public function __construct(protected ?ReturnChargeRate $rate = null) {}

    /** The rate in force: the administrator's setting, 50% unless changed (D55). */
    public function percent(): string
    {
        return ($this->rate ?? app(ReturnChargeRate::class))->percent();
    }

    /**
     * What the original delivery cost, as the order snapshotted it.
     */
    public function originalDelivery(Order $order): Money
    {
        return $order->delivery;
    }

    /**
     * The charge for the parcel coming back.
     */
    public function returnCharge(Order $order, ?string $percent = null): Money
    {
        // A rate frozen on a case is applied as it was; otherwise today's setting,
        // a share or the fixed amount (D55, amended 2026-12-14).
        if ($percent !== null) {
            return $this->originalDelivery($order)->percentage($percent, RoundingMode::HalfAwayFromZero);
        }

        return ($this->rate ?? app(ReturnChargeRate::class))->chargeFor($this->originalDelivery($order));
    }
}
