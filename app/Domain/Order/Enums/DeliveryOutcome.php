<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * What staff confirm happened to a shipped order (D55).
 *
 * Nine outcomes, as the Project Owner listed them. Seven are delivery statuses
 * the order already has. Two only name a situation on top of one:
 * "Return in Progress" is `return_requested`, and "Delivery Charge Collected" is
 * a failed delivery where the customer paid the courier the delivery charge.
 * So the state machine, the order stage (D50) and the storefront API stay as
 * they were.
 */
enum DeliveryOutcome: string
{
    use HasTranslatedLabel;

    case Shipped = 'shipped';
    case InTransit = 'in_transit';
    /** With the courier's rider, on the way to the customer today. */
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case PartiallyDelivered = 'partially_delivered';
    case DeliveryChargeCollected = 'delivery_charge_collected';
    case ReturnInProgress = 'return_in_progress';
    case Returned = 'returned';
    case Cancelled = 'cancelled';
    case FailedDelivery = 'failed_delivery';

    /**
     * What staff choose from when updating a shipped order's delivery
     * (D55, amended 2026-12-14, Project Owner: "the status will be updated is
     * delivered, out for delivery or failed delivery … also partially
     * delivered"). A delivery charge the customer paid is part of a failed
     * delivery; a return comes back through Receive return, not from here.
     * The other cases stay for what was recorded before.
     *
     * @var list<self>
     */
    public const OFFERED = [self::OutForDelivery, self::Delivered, self::PartiallyDelivered, self::FailedDelivery];

    /** The order's delivery status this outcome stands for. */
    public function deliveryStatus(): OrderDeliveryStatus
    {
        return match ($this) {
            self::Shipped => OrderDeliveryStatus::Shipped,
            self::InTransit => OrderDeliveryStatus::InTransit,
            self::OutForDelivery => OrderDeliveryStatus::OutForDelivery,
            self::Delivered => OrderDeliveryStatus::Delivered,
            self::PartiallyDelivered => OrderDeliveryStatus::PartiallyDelivered,
            self::DeliveryChargeCollected, self::FailedDelivery => OrderDeliveryStatus::FailedDelivery,
            self::ReturnInProgress => OrderDeliveryStatus::ReturnRequested,
            self::Returned => OrderDeliveryStatus::Returned,
            self::Cancelled => OrderDeliveryStatus::Cancelled,
        };
    }

    /** Whether the customer kept the goods: the only outcome that earns a profit. */
    public function isDelivered(): bool
    {
        return $this === self::Delivered;
    }

    /**
     * Whether the parcel did not stay with the customer, so its delivery charge,
     * and a return charge once it is back, have to be borne by someone.
     */
    public function isUndelivered(): bool
    {
        return in_array($this, [self::PartiallyDelivered, self::DeliveryChargeCollected, self::FailedDelivery, self::ReturnInProgress, self::Returned], true);
    }

    protected static function statusLabelGroup(): string
    {
        return 'delivery_outcome';
    }
}
