<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\UnfinishedOrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\UnfinishedOrder;
use App\Support\Localization\MobileNumber;
use Illuminate\Support\Facades\DB;

/**
 * A shopper placed their order (D99): what was kept of it is no longer
 * unfinished. One who never left is forgotten; one the shop saw on its list is
 * shown there as ordered, whether they came back by themselves or the shop took
 * the order for them.
 */
class FinishUnfinishedOrder
{
    public function __construct(protected MobileNumber $mobiles) {}

    public function handle(Order $order): void
    {
        $customer = $order->customer;
        $mobile = $this->mobiles->normalise((string) ($customer['mobile'] ?? ($customer['phone'] ?? '')));

        if ($order->website_id === null || $mobile === null) {
            return;
        }

        DB::transaction(function () use ($order, $mobile): void {
            $theirs = UnfinishedOrder::query()
                ->where('website_id', $order->website_id)->where('mobile', $mobile)
                ->where('status', '!=', UnfinishedOrderStatus::Ordered->value)
                ->orderByDesc('last_seen_at')
                ->lockForUpdate()->get();

            // The one the shop followed up, the latest first; the rest are only baskets.
            $followed = $theirs->first(fn (UnfinishedOrder $one) => $one->sms_count > 0 || $one->status !== UnfinishedOrderStatus::Waiting)
                ?? $theirs->first(fn (UnfinishedOrder $one) => $one->hasLeft());

            foreach ($theirs as $one) {
                if (! $one->is($followed)) {
                    $one->delete();
                }
            }

            if ($followed !== null) {
                $followed->transitionTo(UnfinishedOrderStatus::Ordered);
                $followed->order_id = $order->id;
                $followed->save();
            }
        });
    }
}
