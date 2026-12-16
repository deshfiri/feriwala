<?php

namespace App\Domain\Order\Enums;

/**
 * The named steps staff take every order that is not a storefront order
 * through, in one line, as a storefront order is taken (D48):
 *
 *   Pending → Confirmed → Processing → Packing → Packed → Dispatched
 *           → Out for delivery → Delivered
 *
 * Each step is the furthest point it takes one of the order's tracks to. The
 * track moves themselves are the existing ones, with all they do; this only
 * says which comes next.
 */
enum OrderStepAction: string
{
    case Confirm = 'confirm';
    case StartProcessing = 'start_processing';
    case StartPacking = 'start_packing';
    case MarkPacked = 'mark_packed';
    case Dispatch = 'dispatch';
    case OutForDelivery = 'out_for_delivery';
    case MarkDelivered = 'mark_delivered';

    /** The step an order is shown at once this action is done. */
    public function step(): string
    {
        return match ($this) {
            self::Confirm => 'confirmed',
            self::StartProcessing => 'processing',
            self::StartPacking => 'packing',
            self::MarkPacked => 'packed',
            self::Dispatch => 'dispatched',
            self::OutForDelivery => 'out_for_delivery',
            self::MarkDelivered => 'delivered',
        };
    }

    /** The stage everyone sees the order at once this action is done (D50). */
    public function stage(): OrderStage
    {
        return match ($this) {
            self::Confirm => OrderStage::Confirmed,
            self::StartProcessing, self::StartPacking => OrderStage::Processing,
            self::MarkPacked => OrderStage::Packed,
            self::Dispatch => OrderStage::Shipped,
            self::OutForDelivery => OrderStage::OutForDelivery,
            self::MarkDelivered => OrderStage::Delivered,
        };
    }

    public function isDelivery(): bool
    {
        return in_array($this, [self::Dispatch, self::OutForDelivery, self::MarkDelivered], true);
    }

    /** Where the action takes its track, as a status of that track. */
    public function goal(): OrderFulfillmentStatus|OrderDeliveryStatus
    {
        return match ($this) {
            self::Confirm => OrderFulfillmentStatus::SourceAllocationPending,
            self::StartProcessing => OrderFulfillmentStatus::Processing,
            self::StartPacking => OrderFulfillmentStatus::Packing,
            self::MarkPacked => OrderFulfillmentStatus::ReadyForDispatch,
            self::Dispatch => OrderDeliveryStatus::Shipped,
            self::OutForDelivery => OrderDeliveryStatus::OutForDelivery,
            self::MarkDelivered => OrderDeliveryStatus::Delivered,
        };
    }

    /**
     * Each track's usual way through, in order. A status off it (a hold, a
     * cancellation, a failure, a return) is an exception, never a position.
     *
     * @return list<string>
     */
    public static function path(bool $delivery): array
    {
        return $delivery
            ? ['not_shipped', 'courier_assigned', 'shipped', 'in_transit', 'out_for_delivery', 'delivered']
            : ['pending_review', 'source_allocation_pending', 'processing', 'picking', 'packing', 'ready_for_dispatch', 'fulfilled'];
    }

    /** Where a status sits on its track's path; null when it is off the path. */
    public static function position(OrderFulfillmentStatus|OrderDeliveryStatus $status): ?int
    {
        $value = $status === OrderFulfillmentStatus::SupplierConfirmationPending
            ? OrderFulfillmentStatus::SourceAllocationPending->value
            : $status->value;
        $index = array_search($value, self::path($status instanceof OrderDeliveryStatus), true);

        return $index === false ? null : $index;
    }

    public function label(): string
    {
        return __('store_orders.actions.'.$this->value);
    }
}
