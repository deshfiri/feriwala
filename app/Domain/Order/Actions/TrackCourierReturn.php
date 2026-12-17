<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Queries\OrderLineReservation;
use Carbon\CarbonImmutable;

/**
 * Expect a parcel back from the courier, or stop expecting one (return to
 * origin, the gap D56 names).
 *
 * Run by {@see AdvanceOrderDeliveryStatus} on every delivery move, inside its
 * transaction, so a courier update, a delivery outcome staff record (D55) and a
 * resend (D56) all reach it the same way.
 *
 * - **Opens** when an order that went out with a courier is now undelivered:
 *   failed, coming back, returned, cancelled at the courier, partly delivered,
 *   or refunded after a failed delivery. Never for an order that was delivered:
 *   goods coming back from a customer are a return case (D35). Only lines whose stock was committed
 *   to the order are expected back; units still only reserved are given back
 *   by the order's own cancellation, never here. Nor are units a cancellation
 *   already put back on sale, when the courier says only afterwards what became
 *   of the parcel.
 * - **Moves to the latest reason** while it waits (failed, then returned).
 * - **Cancels** when the order goes out again or is delivered after all:
 *   nothing is coming back.
 *
 * Nothing about money: charges are the delivery outcome's (D55) and refunds
 * the undelivered refund's (D56).
 */
class TrackCourierReturn
{
    /** Delivery statuses that mean the parcel, or part of it, is coming back. */
    public const OPENS = [
        OrderDeliveryStatus::FailedDelivery,
        OrderDeliveryStatus::ReturnRequested,
        OrderDeliveryStatus::Returned,
        OrderDeliveryStatus::Cancelled,
        OrderDeliveryStatus::PartiallyDelivered,
        OrderDeliveryStatus::Refunded,
    ];

    /** Delivery statuses that mean the parcel is on the road again, or arrived. */
    public const CLOSES = [
        OrderDeliveryStatus::CourierAssigned,
        OrderDeliveryStatus::Shipped,
        OrderDeliveryStatus::InTransit,
        OrderDeliveryStatus::OutForDelivery,
        OrderDeliveryStatus::Delivered,
    ];

    public function handle(Order $order, OrderDeliveryStatus $to): ?CourierReturn
    {
        $waiting = CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::WaitingForParcel->value)
            ->lockForUpdate()
            ->first();

        if (in_array($to, self::CLOSES, true)) {
            $waiting?->forceFill([
                'status' => CourierReturnStatus::Cancelled,
                'cancelled_at' => CarbonImmutable::now(),
                'cancel_reason' => $to === OrderDeliveryStatus::Delivered
                    ? CourierReturn::CANCELLED_DELIVERED
                    : CourierReturn::CANCELLED_SENT_AGAIN,
            ])->save();

            return $waiting;
        }

        if (! in_array($to, self::OPENS, true)) {
            return null;
        }

        if ($waiting !== null) {
            $waiting->forceFill(['reason' => $to->value])->save();

            return $waiting;
        }

        // Refunded alone says nothing came back: only after a failed attempt does it.
        if ($to === OrderDeliveryStatus::Refunded && ! $this->failedBefore($order)) {
            return null;
        }

        // Delivered once: anything coming back now is the customer's return, a
        // return case of its own (D35), never a parcel the courier failed to deliver.
        if ($order->deliveryStatusHistory()->where('new_status', OrderDeliveryStatus::Delivered->value)->exists()) {
            return null;
        }

        // Never handed to a courier: nothing is out to come back.
        if (! $order->shipments()->exists()) {
            return null;
        }

        // Already received since the parcel last went out: nothing more is coming.
        if ($this->receivedSinceLastSent($order)) {
            return null;
        }

        // A part picked from a warehouse on a line nothing else held carries only its
        // own units out (2026-12-17).
        $lines = $order->items()
            ->with('stockReservation')
            ->where('quantity', '>', 0)
            ->get()
            ->map(fn (OrderItem $item) => ['line' => $item, 'units' => OrderLineReservation::unitsOut($item)])
            ->filter(fn (array $out) => $out['units'] > 0)
            ->values();

        if ($lines->isEmpty()) {
            return null;
        }

        $return = CourierReturn::query()->create([
            'reference' => $this->reference($order),
            'order_id' => $order->id,
            'business_account_id' => $order->business_account_id,
            'website_id' => $order->website_id,
            'reason' => $to->value,
            'status' => CourierReturnStatus::WaitingForParcel,
            'opened_at' => CarbonImmutable::now(),
        ]);

        foreach ($lines as $out) {
            $return->items()->create([
                'order_item_id' => $out['line']->id,
                'quantity_sent' => $out['units'],
            ]);
        }

        return $return;
    }

    /**
     * A partial delivery is recorded (D65): only the units the customer did
     * not keep are coming back. The waiting parcel's lines are brought to
     * those quantities; a line nothing comes back from is dropped. Nothing
     * changes once the parcel has been received.
     *
     * @param  array<int, int>  $returned  units coming back, by order line id
     */
    public function expectOnly(Order $order, array $returned): void
    {
        $waiting = CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::WaitingForParcel->value)
            ->lockForUpdate()
            ->first();

        if ($waiting === null) {
            return;
        }

        foreach ($waiting->items()->get() as $line) {
            $quantity = $returned[$line->order_item_id] ?? 0;

            if ($quantity < 1) {
                $line->delete();

                continue;
            }

            $line->forceFill(['quantity_sent' => min($quantity, $line->quantity_sent)])->save();
        }

        if (! $waiting->items()->exists()) {
            $waiting->forceFill([
                'status' => CourierReturnStatus::Cancelled,
                'cancelled_at' => CarbonImmutable::now(),
                'cancel_reason' => CourierReturn::CANCELLED_DELIVERED,
            ])->save();
        }
    }

    protected function failedBefore(Order $order): bool
    {
        return $order->deliveryStatusHistory()
            ->whereIn('new_status', [
                OrderDeliveryStatus::FailedDelivery->value,
                OrderDeliveryStatus::ReturnRequested->value,
                OrderDeliveryStatus::Returned->value,
            ])
            ->exists();
    }

    protected function receivedSinceLastSent(Order $order): bool
    {
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');

        return CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::Received->value)
            ->when($lastSent !== null, fn ($query) => $query->where('opened_at', '>=', $lastSent))
            ->exists();
    }

    /** RTO-<order reference>, then -2, -3 for later attempts. */
    protected function reference(Order $order): string
    {
        $count = CourierReturn::query()->where('order_id', $order->id)->count();

        return 'RTO-'.$order->reference.($count === 0 ? '' : '-'.($count + 1));
    }
}
