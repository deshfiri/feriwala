<?php

namespace App\Domain\PlatformFee;

use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\Order\WholesalePlatformFee;
use App\Domain\PlatformFee\Actions\RecordOrderPlatformFee;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeRate;
use App\Domain\Supplier\Actions\SettleSupplierPlatformFee;
use App\Domain\Supplier\Models\SupplierPayable;

/**
 * Which Platform fee an order, or what Banij owes a vendor, is under (D140).
 *
 * **Until it is paid, the one in force** (owner's rule of 2026-12-27): an order still
 * "Awaiting payment" follows a new rate, the way its profit follows a new wholesale
 * price. Paid is what the order's own pages call paid
 * ({@see OrderPaymentState::withProfit()}): one paid on delivery once the Partner's
 * profit on it is settled, one paid online the moment its customer's payment is
 * verified.
 *
 * **Once it is paid, its own**, kept with it for good ({@see RecordOrderPlatformFee}).
 *
 * An order paid before there was a Platform fee has none: it stays under the COD fee.
 *
 * **A wholesale order's** is not asked about here: it is part of what the order comes to,
 * and is kept with it from the moment it is placed ({@see WholesalePlatformFee}).
 *
 * **What Banij owes a vendor** goes by the same rule: until Banij pays it, the rate in
 * force; once paid, its own ({@see SettleSupplierPlatformFee}).
 */
class PlatformFeeTerms
{
    public function __construct(protected PlatformFeeRates $rates) {}

    /**
     * The fee kept with the order, or while there is none what would be kept now: not
     * saved, and the same one for everything that asks about this same order again, so
     * a sale is worked out and settled at one rate whatever is set in between.
     *
     * @param  string|null  $paidWith  how it is paid, for an order whose payment does not say yet
     * @return PlatformFee|null null when it has none
     */
    public function of(?Order $order, ?string $paidWith = null): ?PlatformFee
    {
        if ($order === null || $order->source !== OrderSource::Website || $order->payment === null) {
            return null;
        }

        if ($order->platformFee !== null) {
            return $order->platformFee;
        }

        $category = PlatformFeeCategory::forPartnerSelling($paidWith ?? ($order->isCashOnDelivery() ? PlatformFeeCategory::COD : PlatformFeeCategory::ONLINE));
        $rates = $this->ratesFor($order, $category);
        $rate = $rates[$category->value] ?? null;
        $otherWay = $category->otherWayOfPaying();
        $other = $otherWay === null ? null : ($rates[$otherWay->value] ?? null);

        if ($rate === null) {
            return null;
        }

        $fee = new PlatformFee([
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'category' => $category,
            'payment_method' => $category->paymentMethod(),
            'percent' => $rate->charged(),
            'rate_version' => $rate->version,
            'other_category' => $other?->category,
            'other_percent' => $other?->charged(),
            'other_rate_version' => $other?->version,
            'currency_code' => $order->currency_code,
        ]);

        $order->setRelation('platformFee', $fee);

        return $fee;
    }

    /**
     * The fee kept with a vendor's payable when Banij paid it, or while it waits to be
     * paid, the one in force: not saved, and the same one for everything that asks about
     * this same payable again.
     *
     * @param  PlatformFeeRate|null  $rate  the vendor rate in force, where a whole list is asked about at once
     * @return PlatformFee|null null for one paid before vendors had a fee, one that will
     *                          never be paid, and one already charged the COD fee, which keeps that
     */
    public function ofPayable(SupplierPayable $payable, ?PlatformFeeRate $rate = null): ?PlatformFee
    {
        if ($payable->platformFee !== null) {
            return $payable->platformFee;
        }

        if (! $payable->awaitsPayment() || $payable->deliverySuccessFee !== null) {
            return null;
        }

        $rate ??= $this->rates->current(PlatformFeeCategory::Vendor);

        $fee = new PlatformFee([
            'supplier_payable_id' => $payable->id,
            'supplier_id' => $payable->supplier_id,
            'category' => PlatformFeeCategory::Vendor,
            'percent' => $rate->charged(),
            'rate_version' => $rate->version,
            'currency_code' => $payable->currency_code,
        ]);

        $payable->setRelation('platformFee', $fee);

        return $fee;
    }

    /**
     * The rates in force now, or for a paid order the ones that were when it was paid.
     * None when it was paid before there were any.
     *
     * @return array<string, PlatformFeeRate>
     */
    protected function ratesFor(Order $order, PlatformFeeCategory $category): array
    {
        if ($category === PlatformFeeCategory::PartnerCod) {
            return $this->settledUnderTheCodFee($order) ? [] : $this->rates->all();
        }

        $paidAt = $order->payment->completed_at ?? $order->paid_at;

        return $paidAt === null ? $this->rates->all() : $this->rates->at($paidAt);
    }

    /**
     * Whether an order paid on delivery was settled before there was a Platform fee: its
     * profit credited, or the loss it left charged, also while a return of it is open.
     * One settled since has its own kept with it, and is not asked about here.
     */
    protected function settledUnderTheCodFee(Order $order): bool
    {
        $profit = PartnerStorefrontProfit::query()->where('order_id', $order->id)->first(['id', 'order_id', 'status', 'formula_version']);

        return $profit !== null
            && $profit->formula_version < StorefrontProfitCalculator::PLATFORM_FEE_FORMULA
            && (! $profit->status->owesPartner()
                || $profit->figuresAreFixed()
                || OrderDeliveryCharge::query()->codShortfall()->where('order_id', $order->id)->exists());
    }
}
