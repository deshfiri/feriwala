<?php

namespace App\Domain\Order\Queries;

use App\Domain\Courier\Enums\CourierBookingStatus;
use App\Domain\Courier\Models\CourierBookingAttempt;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Enums\OrderCourierStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether an order's details may be revised right now, and if not, why (D38
 * "State rules").
 *
 * Before dispatch — no courier booked or assigned, nothing shipped, the order
 * still open — a revision is allowed. After that, what the courier was given
 * cannot be rewritten from here: a live Steadfast booking cannot be cancelled
 * or updated through its API, so staff are told exactly how to release it
 * first; a parcel already picked up or delivered is corrected through recall,
 * return or a replacement, never by editing the order.
 */
final class OrderRevisionEligibility
{
    /** The order statuses in which nothing has left the warehouse and the order is still open. */
    private const OPEN_BEFORE_DISPATCH = [
        OrderStatus::Draft, OrderStatus::New, OrderStatus::PendingConfirmation,
        OrderStatus::CustomerVerificationPending, OrderStatus::Confirmed, OrderStatus::PaymentPending,
        OrderStatus::Paid, OrderStatus::Processing, OrderStatus::StockReserved,
        OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing,
        OrderStatus::ReadyForPickup, OrderStatus::OnHold,
    ];

    /** Statuses a closed order ends in: corrections there are refunds, returns or a replacement. */
    private const DELIVERED = [OrderStatus::Delivered, OrderStatus::Completed];

    /**
     * The refusal code, or null when the order may be revised.
     *
     * Codes: `closed` (cancelled, expired, returned or refunded), `stored` (a
     * wholesale purchase kept as the Partner's own stock), `delivered`,
     * `in_transit` (picked up or on its way), `courier_booked` (a booking or
     * an assigned courier holds the old details).
     */
    public function blocker(Order $order): ?string
    {
        if (in_array($order->status, self::DELIVERED, true) || $order->delivery_status === OrderDeliveryStatus::Delivered) {
            return 'delivered';
        }

        // On its way: the courier has it, or staff moved the order to Shipped and
        // handed it over before the courier reported the pickup. A storefront order
        // keeps status Shipped after a failure or a refund, so only while its
        // delivery still reads booked or earlier.
        if (in_array($order->courier_status, [OrderCourierStatus::PickedUp, OrderCourierStatus::InTransit], true)
            || in_array($order->delivery_status, [OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery], true)
            || (in_array($order->status, [OrderStatus::Shipped, OrderStatus::InTransit], true)
                && in_array($order->delivery_status, [OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::CourierAssigned], true))) {
            return 'in_transit';
        }

        // Paid and kept at Banij Warehouse as the Partner's own stock: nothing
        // left to deliver or revise, but not closed either — it may still be
        // cancelled while none of its units are used.
        if ($order->status === OrderStatus::Stored) {
            return 'stored';
        }

        if (! in_array($order->status, self::OPEN_BEFORE_DISPATCH, true)) {
            return $order->status === OrderStatus::CourierAssigned ? 'courier_booked' : 'closed';
        }

        if ($order->courier_status !== OrderCourierStatus::Unassigned
            || $order->delivery_status !== OrderDeliveryStatus::NotShipped
            || self::hasLiveCourierBooking($order)) {
            return 'courier_booked';
        }

        return null;
    }

    public function allows(Order $order): bool
    {
        return $this->blocker($order) === null;
    }

    /**
     * A parcel the courier has, or may have: a shipment that has not been
     * cancelled, or a booking still on its way to one (pending or uncertain).
     *
     * A booking that was made stays `booked` on the record for good, so it says
     * nothing once there is a shipment: the shipment does. Read from the booking,
     * a parcel the courier had cancelled was held for ever, and its order could
     * never be cancelled (found 2026-12-17).
     */
    public static function hasLiveCourierBooking(Order $order): bool
    {
        return Shipment::query()
            ->where('order_id', $order->id)
            ->where('status', '<>', OrderCourierStatus::Cancelled->value)
            ->exists()
            || self::unsettledBookings($order)->exists();
    }

    /**
     * A courier was booked for it once, whatever became of the parcel: from then on
     * only staff cancel it, as only they know where its goods are (2026-12-17).
     */
    public static function wasEverBooked(Order $order): bool
    {
        return Shipment::query()->where('order_id', $order->id)->exists() || self::unsettledBookings($order)->exists();
    }

    /**
     * Its parcel was handed over once. Read from the history: a parcel that failed to
     * be delivered, and was then cancelled, reads Cancelled like one that never left.
     */
    public static function everHandedOver(Order $order): bool
    {
        return OrderStage::everLeft($order) || $order->deliveryStatusHistory()
            ->whereIn('new_status', [
                OrderDeliveryStatus::Shipped->value, OrderDeliveryStatus::InTransit->value, OrderDeliveryStatus::OutForDelivery->value,
                OrderDeliveryStatus::Delivered->value, OrderDeliveryStatus::PartiallyDelivered->value, OrderDeliveryStatus::FailedDelivery->value,
            ])
            ->exists();
    }

    /**
     * Bookings whose parcel Banij has no shipment for: the courier has not
     * answered, or its answer was lost.
     *
     * @return Builder<CourierBookingAttempt>
     */
    public static function unsettledBookings(Order $order): Builder
    {
        return CourierBookingAttempt::query()
            ->where('order_id', $order->id)
            ->whereNull('shipment_id')
            ->whereIn('status', array_map(
                fn (CourierBookingStatus $status) => $status->value,
                array_filter(CourierBookingStatus::cases(), fn (CourierBookingStatus $status) => $status->isLive()),
            ));
    }
}
