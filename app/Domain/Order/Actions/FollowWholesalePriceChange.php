<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\StorefrontProfitStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\PartnerStorefrontProfit;
use Illuminate\Log\LogManager;
use Throwable;

/**
 * A product's wholesale price changed: every Storefront profit on it that has
 * not been credited is worked out again on the new price, so the Partner sees
 * what they will now earn (owner's decision of 2026-12-05). A profit already
 * credited is never touched — it stays on the price it was paid on.
 *
 * The payout itself does not depend on this: the minute sweep works a profit
 * out again, on the price of that moment, before it credits it. This only keeps
 * what is shown in step. Each order on its own; one that fails is logged and
 * left for the sweep.
 */
class FollowWholesalePriceChange
{
    public function __construct(
        protected SettleStorefrontProfit $settle,
        protected LogManager $log,
    ) {}

    /**
     * @return int how many profits were worked out again
     */
    public function handle(int $productId): int
    {
        $orderIds = PartnerStorefrontProfit::query()
            ->whereNotIn('status', [StorefrontProfitStatus::Released->value, StorefrontProfitStatus::Reversed->value, StorefrontProfitStatus::Cancelled->value])
            ->whereExists(fn ($line) => $line->from('order_items')
                ->whereColumn('order_items.order_id', 'partner_storefront_profits.order_id')
                ->where('order_items.product_id', $productId))
            ->pluck('order_id');

        $count = 0;

        foreach (Order::query()->whereIn('id', $orderIds)->lazyById() as $order) {
            try {
                if ($this->settle->recalculate($order) !== null) {
                    $count++;
                }
            } catch (Throwable $throwable) {
                $this->log->channel('wallet')->error('A Storefront profit could not follow a wholesale price change', [
                    'order' => $order->reference,
                    'product' => $productId,
                    'error' => $throwable->getMessage(),
                ]);
            }
        }

        return $count;
    }
}
