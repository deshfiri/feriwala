<?php

namespace App\Domain\Order\Enums;

use App\Domain\Order\Models\Order;
use App\Support\Status\HasTranslatedLabel;

/**
 * The one status everybody sees for an order (D50): staff, Partners and the
 * customer's tracking page alike.
 *
 * Seven steps in the order an order takes them — Pending, Confirmed,
 * Processing, Packed, Shipped, Out for delivery, Delivered — and seven
 * exceptions that can interrupt them.
 *
 * **Worked out, never set.** The order's own status and its fulfilment,
 * delivery and courier tracks stay the engine: each keeps its own moves,
 * history, ledger and payment consequences, and the frozen storefront contract
 * keeps reading them. The stage is what those tracks, and any return or
 * exchange case on the order, add up to — stored on the order so lists filter
 * and count by it, and rewritten whenever one of them moves
 * ({@see Order::refreshStage()}).
 */
enum OrderStage: string
{
    use HasTranslatedLabel;

    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';

    case OnHold = 'on_hold';
    case Cancelled = 'cancelled';
    case DeliveryFailed = 'delivery_failed';
    case PartiallyDelivered = 'partially_delivered';
    case Returned = 'returned';
    case ExchangeRequested = 'exchange_requested';
    case Exchanged = 'exchanged';

    /**
     * A wholesale purchase kept at Banij Warehouse as the Partner's own stock
     * (D34, amended 2026-12-14): it is complete, and nothing is shipped.
     */
    case Stored = 'stored';

    /**
     * The steps, in order.
     *
     * @return list<self>
     */
    public static function steps(): array
    {
        return [self::Pending, self::Confirmed, self::Processing, self::Packed, self::Shipped, self::OutForDelivery, self::Delivered];
    }

    /**
     * The exceptions, in the order a list shows them.
     *
     * @return list<self>
     */
    public static function exceptions(): array
    {
        return [self::OnHold, self::DeliveryFailed, self::PartiallyDelivered, self::ExchangeRequested, self::Exchanged, self::Returned, self::Cancelled, self::Stored];
    }

    public function isStep(): bool
    {
        return in_array($this, self::steps(), true);
    }

    /**
     * Where a step sits in the list; null for an exception.
     */
    public function position(): ?int
    {
        $index = array_search($this, self::steps(), true);

        return $index === false ? null : $index;
    }

    /**
     * What an order's tracks and cases add up to.
     *
     * Read from the latest point of an order's life backwards, so the first
     * signal that holds wins: an order that was delivered and then exchanged is
     * Exchanged, not Delivered; a delivered order is Delivered whatever its
     * fulfilment track still says.
     *
     * @param  ReturnCaseType|null  $caseType  the order's latest return or exchange case still standing, if any
     * @param  ReturnStatus|null  $caseStatus  that case's status
     * @param  bool  $replacementDelivered  an exchange's replacement order has reached the customer
     */
    public static function of(Order $order, ?ReturnCaseType $caseType = null, ?ReturnStatus $caseStatus = null, bool $replacementDelivered = false): self
    {
        // Kept at Banij Warehouse: complete, with nothing to ship.
        if ($order->status === OrderStatus::Stored) {
            return self::Stored;
        }

        $status = $order->status;
        $fulfilment = $order->fulfillment_status;
        $delivery = $order->delivery_status;
        $courier = $order->courier_status;

        // Ended before anything left: cancelled, refunds included.
        if ($status === OrderStatus::Cancelled
            || (in_array($status, [OrderStatus::RefundPending, OrderStatus::PartiallyRefunded, OrderStatus::Refunded], true) && ! self::everLeft($order))
            || ($fulfilment === OrderFulfillmentStatus::Cancelled && ! self::everLeft($order))
            || $delivery === OrderDeliveryStatus::Cancelled) {
            return self::Cancelled;
        }

        // An exchange is asked for until it is complete: its case settled AND its
        // replacement delivered. A settled case whose new parcel is still on its way
        // is not exchanged yet.
        if ($caseType === ReturnCaseType::Exchange && $caseStatus !== null) {
            if ($caseStatus === ReturnStatus::Completed && $replacementDelivered) {
                return self::Exchanged;
            }

            if ($caseStatus === ReturnStatus::Completed || ! $caseStatus->isTerminal()) {
                return self::ExchangeRequested;
            }
        }

        // Back with Banij: a completed return, or a parcel the courier brought back.
        if (in_array($status, [OrderStatus::Returned, OrderStatus::RefundPending, OrderStatus::PartiallyRefunded, OrderStatus::Refunded], true)
            || in_array($delivery, [OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded], true)
            // A parcel the courier brought back, unless the order has since been sent again (D56).
            || ($courier === OrderCourierStatus::ReturnedToOrigin && ! self::outAgain($delivery))
            // A return is Returned once its parcel is back with Banij, whatever the money still owes.
            || ($caseType === ReturnCaseType::Return && $caseStatus !== null && $caseStatus->hasParcel() && $caseStatus !== ReturnStatus::InspectionRejected)) {
            return self::Returned;
        }

        if ($status === OrderStatus::OnHold || $fulfilment === OrderFulfillmentStatus::OnHold || $delivery === OrderDeliveryStatus::OnHold) {
            return self::OnHold;
        }

        if ($delivery === OrderDeliveryStatus::PartiallyDelivered || $courier === OrderCourierStatus::PartiallyDelivered) {
            // Called by what the customer kept, once staff recorded it, whatever the courier
            // called it (D74): nothing is a failed delivery, and everything is delivered.
            return match ($order->shownDeliveryStatus()) {
                OrderDeliveryStatus::FailedDelivery => self::DeliveryFailed,
                OrderDeliveryStatus::Delivered => self::Delivered,
                default => self::PartiallyDelivered,
            };
        }

        if (in_array($status, [OrderStatus::Delivered, OrderStatus::Completed, OrderStatus::ReturnRequested, OrderStatus::ReturnApproved, OrderStatus::Returning], true)
            || in_array($delivery, [OrderDeliveryStatus::Delivered, OrderDeliveryStatus::ReturnRequested], true)
            || $courier === OrderCourierStatus::Delivered) {
            return self::Delivered;
        }

        if ($delivery === OrderDeliveryStatus::FailedDelivery
            || (($status === OrderStatus::DeliveryFailed || $courier === OrderCourierStatus::FailedDelivery) && ! self::outAgain($delivery))) {
            return self::DeliveryFailed;
        }

        if ($delivery === OrderDeliveryStatus::OutForDelivery || $courier === OrderCourierStatus::OutForDelivery) {
            return self::OutForDelivery;
        }

        if (self::left($order)) {
            return self::Shipped;
        }

        if ($status === OrderStatus::ReadyForPickup || $status === OrderStatus::CourierAssigned
            || in_array($fulfilment, [OrderFulfillmentStatus::ReadyForDispatch, OrderFulfillmentStatus::Fulfilled, OrderFulfillmentStatus::PartiallyFulfilled], true)) {
            return self::Packed;
        }

        if (in_array($status, [OrderStatus::Processing, OrderStatus::StockReserved, OrderStatus::ReadyForFulfillment, OrderStatus::Picking, OrderStatus::Packing], true)
            || in_array($fulfilment, [OrderFulfillmentStatus::Processing, OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing], true)) {
            return self::Processing;
        }

        if (in_array($status, [OrderStatus::Confirmed, OrderStatus::Paid], true)
            || in_array($fulfilment, [OrderFulfillmentStatus::SourceAllocationPending, OrderFulfillmentStatus::SupplierConfirmationPending], true)) {
            return self::Confirmed;
        }

        return self::Pending;
    }

    /**
     * The seven steps as a tracking page draws them: done, current or still
     * to come, and the exception standing in the way, if any.
     *
     * An exception after delivery (partly delivered, an exchange, a return)
     * keeps every step done, unless the caller says a returned order never got
     * that far; a failed delivery keeps the steps up to Shipped;
     * a hold or a cancellation keeps the steps the caller says were reached
     * (none when it does not say).
     *
     * @return array{steps: list<array{key: string, label: string, state: string}>, exception: array{key: string, label: string, tone: string}|null}
     */
    public function tracking(?self $reached = null): array
    {
        // Where the steps stand: this step itself, or the last one reached before the exception.
        $base = match (true) {
            $this->isStep() => $this,
            // Back without having reached the customer, when the caller says how far it got.
            $this === self::Returned => $reached ?? self::Delivered,
            in_array($this, [self::PartiallyDelivered, self::ExchangeRequested, self::Exchanged], true) => self::Delivered,
            // A failed attempt was on its way.
            $this === self::DeliveryFailed => self::Shipped,
            // Paid and kept at Banij Warehouse: confirmed, and nothing after it.
            $this === self::Stored => self::Confirmed,
            default => $reached,
        };
        $at = $base?->position();

        $state = function (self $step) use ($at): string {
            if ($at === null || $step->position() > $at) {
                return 'upcoming';
            }

            // The step it is at is under way, unless it is the last or an exception stands.
            return $step->position() === $at && $this->isStep() && $this !== self::Delivered ? 'current' : 'done';
        };

        return [
            'steps' => array_map(fn (self $step) => ['key' => $step->value, 'label' => $step->label(), 'state' => $state($step)], self::steps()),
            'exception' => $this->isStep() ? null : ['key' => $this->value, 'label' => $this->label(), 'tone' => $this->tone()],
        ];
    }

    public function tone(): string
    {
        return match ($this) {
            self::Delivered, self::Exchanged, self::Stored => 'success',
            self::OnHold, self::DeliveryFailed, self::PartiallyDelivered, self::ExchangeRequested => 'warning',
            self::Cancelled => 'danger',
            self::Returned, self::Pending => 'neutral',
            default => 'info',
        };
    }

    /**
     * Whether the parcel has been handed to the courier: the order's own
     * status says so, or its delivery or courier track has gone past booking.
     */
    /**
     * The order is on its way again after a failed attempt (D56): the delivery
     * track has moved back onto the road, whatever the courier said last time.
     */
    protected static function outAgain(?OrderDeliveryStatus $delivery): bool
    {
        return in_array($delivery, [
            OrderDeliveryStatus::CourierAssigned,
            OrderDeliveryStatus::Shipped,
            OrderDeliveryStatus::InTransit,
            OrderDeliveryStatus::OutForDelivery,
        ], true);
    }

    protected static function left(Order $order): bool
    {
        return in_array($order->status, [OrderStatus::Shipped, OrderStatus::InTransit], true)
            || in_array($order->delivery_status, [OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit], true)
            || in_array($order->courier_status, [OrderCourierStatus::PickedUp, OrderCourierStatus::InTransit], true);
    }

    /**
     * Whether the parcel was ever handed over, wherever it is now: anything on
     * the delivery or courier track past booking, or an order status from
     * dispatch on.
     */
    public static function everLeft(Order $order): bool
    {
        return ! in_array($order->delivery_status, [OrderDeliveryStatus::NotShipped, OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::OnHold, OrderDeliveryStatus::Cancelled], true)
            || ! in_array($order->courier_status, [OrderCourierStatus::Unassigned, OrderCourierStatus::Assigned, OrderCourierStatus::PickupRequested, OrderCourierStatus::Cancelled], true)
            || in_array($order->status, [OrderStatus::Shipped, OrderStatus::InTransit, OrderStatus::Delivered, OrderStatus::Completed, OrderStatus::DeliveryFailed, OrderStatus::ReturnRequested, OrderStatus::ReturnApproved, OrderStatus::Returning, OrderStatus::Returned], true);
    }

    protected static function statusLabelGroup(): string
    {
        return 'order_stage';
    }
}
