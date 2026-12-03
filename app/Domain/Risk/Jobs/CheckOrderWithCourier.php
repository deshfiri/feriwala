<?php

namespace App\Domain\Risk\Jobs;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Risk\Actions\AssessOrderRisk;
use App\Domain\Risk\Actions\HoldOrderForReview;
use App\Domain\Risk\Courier\CourierHistory;
use App\Domain\Risk\Courier\CourierHistorySettings;
use App\Domain\Risk\OrderHolds;
use App\Domain\Risk\RiskSettings;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Ask Steadfast about a new order's customer, look at the order again with the
 * answer, and stop it if it is now too risky and nobody has started on it (D47).
 */
class CheckOrderWithCourier implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $backoff = 60;

    public function __construct(
        public readonly int $orderId,
    ) {}

    public function handle(RiskSettings $settings, CourierHistory $couriers, AssessOrderRisk $assess, HoldOrderForReview $hold): void
    {
        /** @var Order|null $order */
        $order = Order::query()->find($this->orderId);

        if ($order === null || ! $settings->enabled() || ! $settings->on('auto_courier_check')) {
            return;
        }

        $mobile = $order->customer['mobile'] ?? null;
        $open = [OrderStatus::CustomerVerificationPending, OrderStatus::OnHold, ...OrderHolds::HOLDABLE];

        if (! is_string($mobile) || ! in_array($order->status, $open, true)) {
            return;
        }

        $couriers->ask($mobile, [CourierHistorySettings::STEADFAST]);

        $assess->again($order);
        $hold->ifRisky($order);
    }
}
