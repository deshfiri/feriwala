<?php

namespace App\Domain\PlatformFee;

use App\Domain\Order\Enums\OrderPaymentState;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\Order\Queries\StorefrontProfitCalculator;
use App\Domain\PlatformFee\Actions\RecordOrderPlatformFee;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\Models\PlatformFee;
use App\Domain\PlatformFee\Models\PlatformFeeRate;

/**
 * Which Platform fee an order is under (D140).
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
        $other = $rates[$category->otherWayOfPaying()->value] ?? null;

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
