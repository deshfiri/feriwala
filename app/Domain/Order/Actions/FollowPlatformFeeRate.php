<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryCharge;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use App\Domain\PlatformFee\Enums\PlatformFeeCategory;
use App\Domain\PlatformFee\PlatformFeeRates;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * The Platform fee's rate changed: every cash-on-delivery sale still awaiting payment
 * and worked out at an earlier one is worked out again, so the Partner and staff are
 * shown what will be paid (D140, the owner's rule of 2026-12-27). One already paid is
 * never touched, nor one paid online, whose rate was fixed when its customer paid.
 *
 * The payout itself does not depend on this: the minute sweep works a profit out again,
 * at the rate of that moment, before it credits it. Each order on its own; one that
 * fails is logged and left for the next run.
 */
class FollowPlatformFeeRate
{
    public function __construct(
        protected SettleStorefrontProfit $settle,
        protected PlatformFeeRates $rates,
        protected LogManager $log,
    ) {}

    /**
     * @param  int  $limit  how many at most, the newest first; the next run finds the rest
     * @return int how many were worked out again
     */
    public function handle(int $limit): int
    {
        $orderIds = PartnerStorefrontProfit::query()
            // An exchange of the order may have been settled first, and fixed its rate.
            ->leftJoin('platform_fees', 'platform_fees.order_id', '=', 'partner_storefront_profits.order_id')
            ->whereIn('partner_storefront_profits.status', StorefrontProfitStatus::owing())
            ->whereRaw(
                "(partner_storefront_profits.breakdown->>'platform_fee_percent') IS DISTINCT FROM COALESCE(platform_fees.percent::text, ?)",
                [$this->rates->current(PlatformFeeCategory::PartnerCod)->charged()],
            )
            ->whereHas('order.payment', fn (Builder $payment) => $payment->whereNull('gateway'))
            // A loss it left was charged already, at the fee it was charged with.
            ->whereDoesntHave('payable')
            ->whereNotExists(OrderDeliveryCharge::query()->codShortfall()->whereColumn('order_delivery_charges.order_id', 'partner_storefront_profits.order_id'))
            ->orderByDesc('partner_storefront_profits.id')
            ->limit($limit)
            ->pluck('partner_storefront_profits.order_id');

        $count = 0;

        foreach (Order::query()->whereIn('id', $orderIds)->lazyById() as $order) {
            try {
                if ($this->settle->recalculate($order) !== null) {
                    $count++;
                }
            } catch (Throwable $throwable) {
                $this->log->channel('wallet')->error('A Storefront profit could not follow a Platform fee change', [
                    'order' => $order->reference,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        return $count;
    }
}
