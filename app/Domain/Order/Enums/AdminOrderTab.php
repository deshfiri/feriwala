<?php

namespace App\Domain\Order\Enums;

/**
 * The tabs across the top of the order lists: "All", then one per stage
 * (D50) — the seven steps in order, then the exceptions.
 *
 * Nothing of its own is stored: a tab shows the orders whose stage it names,
 * and an order moves between tabs only because one of its tracks moved.
 */
enum AdminOrderTab: string
{
    case All = 'all';
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case OnHold = 'on_hold';
    case DeliveryFailed = 'delivery_failed';
    case PartiallyDelivered = 'partially_delivered';
    case ExchangeRequested = 'exchange_requested';
    case Exchanged = 'exchanged';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /** Wholesale purchases kept at Banij Warehouse (D34, amended 2026-12-14). */
    case Stored = 'stored';

    /**
     * The stage this tab shows; null for "All".
     */
    public function stage(): ?OrderStage
    {
        return $this === self::All ? null : OrderStage::from($this->value);
    }
}
