<?php

namespace App\Domain\Order;

use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\StoreOrderStep;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Order\Models\OrderReturn;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;

/**
 * When a courier may be booked, and when goods may be handed over (D50).
 *
 * Fulfilment, delivery and the courier are separate state machines, but they
 * are not independent:
 *
 * - **Booking** — a courier assigned, a pickup requested, the label issued —
 *   happens once the order is Confirmed: "Move to Processing" books the
 *   courier, and the label is issued with the booking.
 * - **Processing needs a label.** Nothing moves into Processing, Packed or out
 *   of the warehouse until its parcel is booked and labelled ({@see hasLabel()}).
 * - **Handover** — the parcel shipped, picked up, on its way — needs the goods
 *   packed: Ready for dispatch (or Fulfilled) for an order of Banij's own, and
 *   Dispatched for a Storefront order, which moves through its own steps.
 *
 * What it does not do: hold or cancel are always allowed, and a track already
 * under way is never blocked, so putting fulfilment on hold later cannot strand
 * a parcel that is already travelling.
 *
 * One rule in one place: the manual status endpoints, shipment creation, the
 * courier bookings, the step buttons and the screens' offered moves all ask this.
 */
class DispatchGate
{
    /** The courier moves that book a parcel rather than hand it over. */
    public const BOOKING_COURIER = [OrderCourierStatus::Assigned, OrderCourierStatus::PickupRequested];

    /** Delivery statuses that put a parcel on the road again. */
    public const BACK_ON_THE_ROAD = [
        OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped,
        OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery,
    ];

    /**
     * The order's delivery failed and it has not been sent again since (D56): it
     * goes out again only by being sent again, which records the attempt, who pays
     * for the trip, and the stock that leaves (2026-12-18).
     */
    public static function failedSinceLastSent(Order $order): bool
    {
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');

        return $order->deliveryStatusHistory()
            ->where('new_status', OrderDeliveryStatus::FailedDelivery->value)
            ->when($lastSent !== null, fn ($query) => $query->where('changed_at', '>', $lastSent))
            ->exists();
    }

    /**
     * Its parcel came back and was counted into stock since it was last sent: those
     * units are on the shelf, so nothing puts it on the road again but sending it
     * again, which takes them out ({@see ResendUndeliveredOrder}).
     */
    public static function parcelBackSinceLastSent(Order $order): bool
    {
        $lastSent = OrderRedelivery::query()->where('order_id', $order->id)->max('created_at');

        return CourierReturn::query()
            ->where('order_id', $order->id)
            ->where('status', CourierReturnStatus::Received->value)
            ->when($lastSent !== null, fn ($query) => $query->where('opened_at', '>=', $lastSent))
            ->exists();
    }

    /**
     * Whether goods may be handed over: they are packed.
     */
    public function isOpen(Order $order): bool
    {
        if ($this->awaitsExchangePayment($order)) {
            return false;
        }

        return $order->source === OrderSource::Website
            ? StoreOrderStep::hasDispatched($order->status)
            : $order->fulfillment_status->isReadyForDispatch();
    }

    /**
     * Whether a courier may be booked and a label issued: the order is
     * Confirmed, or further on (D50, as clarified by the Project Owner).
     */
    public function mayBook(Order $order): bool
    {
        // A replacement the customer pays for online waits for that payment.
        if ($this->awaitsExchangePayment($order)) {
            return false;
        }

        // Stopped for a person: nothing is booked until it is let go on.
        if ($order->source !== OrderSource::Website && $order->status === OrderStatus::OnHold) {
            return false;
        }

        // A vendor's goods for it are not yet with Banij and approved (D131).
        if ($this->awaitsVendorGoods($order)) {
            return false;
        }

        if ($this->isOpen($order)) {
            return true;
        }

        if ($order->source === OrderSource::Website) {
            return in_array(StoreOrderStep::for($order->status), [StoreOrderStep::Confirmed, StoreOrderStep::Processing, StoreOrderStep::Packing, StoreOrderStep::Packed], true);
        }

        // A wholesale order is Confirmed by its payment, which leaves the
        // fulfilment track where it started (found 2026-12-16: none could be booked).
        if ($order->status === OrderStatus::Paid && $order->fulfillment_status === OrderFulfillmentStatus::PendingReview) {
            return true;
        }

        return in_array($order->fulfillment_status, [
            OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::SupplierConfirmationPending,
            OrderFulfillmentStatus::Processing, OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing,
            OrderFulfillmentStatus::PartiallyFulfilled,
        ], true);
    }

    /**
     * Whether a vendor still has to supply, hand over or have Banij check goods
     * for this order (D131): a commitment that is neither approved nor closed.
     * A rejected or failed one is no longer in the way: its line goes back to
     * staff for another source.
     */
    public function awaitsVendorGoods(Order $order): bool
    {
        return SupplierFulfilmentCommitment::query()
            ->whereHas('orderItem', fn ($query) => $query->where('order_id', $order->id)->whereNull('superseded_by_revision_id'))
            ->whereIn('status', [
                FulfilmentCommitmentStatus::AwaitingConfirmation->value,
                FulfilmentCommitmentStatus::Confirmed->value,
                FulfilmentCommitmentStatus::Preparing->value,
                FulfilmentCommitmentStatus::Ready->value,
                FulfilmentCommitmentStatus::HandedOver->value,
                FulfilmentCommitmentStatus::UnderVerification->value,
            ])
            ->exists();
    }

    /**
     * An exchange's replacement whose customer pays online, not yet paid: it is
     * neither booked nor handed over until the payment arrives (D35, amended
     * 2027-01-16). Cash on delivery is collected by the courier, so it never waits.
     */
    public function awaitsExchangePayment(Order $order): bool
    {
        if ($order->source !== OrderSource::Exchange || $order->exchange_return_id === null) {
            return false;
        }

        return OrderReturn::query()
            ->whereKey($order->exchange_return_id)
            ->where('exchange_payment_method', ExchangePaymentMethod::Online->value)
            ->where('exchange_difference_state', 'collection_pending')
            ->exists();
    }

    /**
     * Whether the order's parcel has a label: its latest parcel still going
     * has a current label version. What "Packed" waits for.
     */
    public function hasLabel(Order $order): bool
    {
        $parcel = Shipment::query()
            ->where('order_id', $order->id)
            ->where('status', '!=', OrderCourierStatus::Cancelled->value)
            ->latest('id')
            ->first();

        return $parcel !== null && $parcel->currentLabel()->exists();
    }

    /**
     * @param  OrderDeliveryStatus|null  $endingAt  where a recorded delivery outcome takes the
     *                                              order, when this move is a step on its way
     */
    public function blocksDelivery(Order $order, OrderDeliveryStatus $to, ?OrderDeliveryStatus $endingAt = null): bool
    {
        // A move the state machine does not allow is its refusal to make, not this one's.
        if (! in_array($to, $order->delivery_status->transitionsTo(), true)) {
            return false;
        }

        // A failed delivery goes out again only by being sent again (D56, 2026-12-18),
        // which records the attempt first and so is never held here. A recorded outcome
        // only passes these steps on its way: to "delivered after all", unless the parcel
        // was counted back in; to a failed or returned delivery, always.
        if (in_array($to, [OrderDeliveryStatus::NotShipped, ...self::BACK_ON_THE_ROAD], true)) {
            $toUndelivered = $endingAt !== null
                && ! in_array($endingAt, [...self::BACK_ON_THE_ROAD, OrderDeliveryStatus::Delivered, OrderDeliveryStatus::PartiallyDelivered], true);

            if (! $toUndelivered && self::parcelBackSinceLastSent($order)) {
                return true;
            }

            if ($endingAt === null && self::failedSinceLastSent($order)) {
                return true;
            }
        }

        if ($this->isOpen($order) || in_array($to, [OrderDeliveryStatus::OnHold, OrderDeliveryStatus::Cancelled], true)) {
            return false;
        }

        // Booked once Confirmed: the courier is assigned, nothing has left.
        if ($to === OrderDeliveryStatus::CourierAssigned) {
            return ! $this->mayBook($order);
        }

        // Anything else from not shipped, or the handover itself, waits for packed goods.
        return in_array($order->delivery_status, [OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::CourierAssigned], true);
    }

    public function blocksCourier(Order $order, OrderCourierStatus $to): bool
    {
        if (! in_array($to, $order->courier_status->transitionsTo(), true)) {
            return false;
        }

        if ($this->isOpen($order) || $to === OrderCourierStatus::Cancelled) {
            return false;
        }

        if (in_array($to, self::BOOKING_COURIER, true)) {
            return ! $this->mayBook($order);
        }

        // Booking (assigned, pickup asked for) is as far as an unpacked order goes;
        // a parcel already on its way is never stopped.
        return in_array($order->courier_status, [OrderCourierStatus::Unassigned, OrderCourierStatus::Assigned, OrderCourierStatus::PickupRequested], true);
    }

    /**
     * Why it is closed, in words, for the person who tried.
     */
    public function refusal(Order $order): string
    {
        if (self::parcelBackSinceLastSent($order)) {
            return __('orders.admin.refused.parcel_back_send_again');
        }

        if (self::failedSinceLastSent($order)) {
            return __('orders.admin.refused.failed_send_again');
        }

        if ($this->awaitsExchangePayment($order)) {
            return __('orders.admin.refused.exchange_payment_first');
        }

        if (! $this->mayBook($order)) {
            return __('orders.admin.refused.confirm_first');
        }

        if ($order->source === OrderSource::Website) {
            return __('store_orders.refused.not_yet_dispatched');
        }

        return __('orders.admin.refused.fulfilment_first', [
            'status' => $order->fulfillment_status->label(),
            'needed' => OrderFulfillmentStatus::ReadyForDispatch->label(),
        ]);
    }
}
