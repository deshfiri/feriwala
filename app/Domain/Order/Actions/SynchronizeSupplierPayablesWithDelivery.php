<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Supplier\Actions\CancelSupplierPayable;
use App\Domain\Supplier\Actions\EvaluateSupplierPayableEligibility;
use App\Domain\Supplier\Actions\ReverseSupplierPayable;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Models\User;

/**
 * What a move on the order's delivery axis means for its Supplier payables
 * (Advanced Order Management batch, Commit 4 — closes P13-26).
 *
 * `RecordSupplierPayableDelivery` was always a stand-in for a real fulfilment
 * handover event (its own docblock says so): "when fulfilment lands, its
 * handover event calls this same action instead of a person." Reaching
 * {@see OrderDeliveryStatus::Delivered} is that event — every Supplier
 * payable on the order is marked delivered the same way, automatically,
 * through the same idempotent {@see EvaluateSupplierPayableEligibility}
 * every other caller already uses. Nothing here marks an order Delivered by
 * itself; that is `AdvanceOrderDeliveryStatus`'s decision, made before this
 * runs, in the same transaction.
 *
 * {@see OrderDeliveryStatus::Cancelled} and `::Returned` end the order's delivery for
 * good: what a Vendor still has for it is withdrawn, payable and all
 * ({@see GiveBackOrderStock::fromVendors()}, 2026-12-29: the Vendor was left
 * preparing goods it would not be paid for). What Banij bought for it stays with
 * the order, until that is cancelled or its parcel is counted in.
 *
 * {@see OrderDeliveryStatus::FailedDelivery} may be sent again, so it ends only
 * what the delivery itself would have earned: a payable from before D131. All three
 * reuse the existing {@see CancelSupplierPayable::handle()} — it is a no-op for one
 * already `Eligible`/`Settled`/reversed, exactly the "only `Pending` moves"
 * rule the order-cancellation path already relies on.
 *
 * **Reversing an already-`Eligible`/`Settled` payable for a return is
 * deliberately left to the existing Return domain**
 * ({@see ReceiveReturnedItems} →
 * {@see ReverseSupplierPayable}), which already
 * reverses per `OrderReturnItem` at the exact quantity received back. This
 * coarser delivery-status axis has no return-item-level quantity breakdown
 * to reverse against, so duplicating that logic here would either guess at a
 * quantity or reverse the whole payable regardless of how much actually came
 * back — the Return domain already does this correctly and is the one path
 * for it.
 */
class SynchronizeSupplierPayablesWithDelivery
{
    /** The moves after which nobody gets the goods on this delivery any more. */
    public const ENDS = [OrderDeliveryStatus::Cancelled, OrderDeliveryStatus::Returned];

    public function __construct(
        protected EvaluateSupplierPayableEligibility $eligibility,
        protected CancelSupplierPayable $cancelPayables,
        protected GiveBackOrderStock $stock,
    ) {}

    /** Within the caller's transaction; for {@see ENDS}, with the order's vendor orders locked before the order. */
    public function handle(Order $order, OrderDeliveryStatus $to, ?string $reason, ?User $actor = null): void
    {
        $reason ??= 'Delivery did not complete.';

        if (in_array($to, self::ENDS, true)) {
            $this->stock->fromVendors($order, $actor, $reason, goodsAway: true);
        }

        match ($to) {
            OrderDeliveryStatus::Delivered => $this->markDelivered($order),
            OrderDeliveryStatus::FailedDelivery => $this->cancelPayables->handle($order, $reason, earnedByDeliveryOnly: true),
            OrderDeliveryStatus::Cancelled,
            OrderDeliveryStatus::Returned => $this->cancelPayables->handle($order, $reason),
            default => null,
        };
    }

    protected function markDelivered(Order $order): void
    {
        SupplierPayable::query()
            ->where('order_id', $order->id)
            ->get()
            ->each(fn (SupplierPayable $payable) => $this->eligibility->markDelivered($payable));
    }
}
