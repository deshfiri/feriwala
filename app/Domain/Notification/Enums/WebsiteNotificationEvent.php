<?php

namespace App\Domain\Notification\Enums;

use App\Domain\Order\Enums\OrderStatus;

/**
 * What a website tells its customer about their order (D42): one message
 * per moment, by email (free) and, where the shop pays for it, by SMS.
 */
enum WebsiteNotificationEvent: string
{
    case OrderConfirmed = 'order_confirmed';
    case PaymentReceived = 'payment_received';
    case OrderDispatched = 'order_dispatched';
    case OrderDelivered = 'order_delivered';
    case OrderCancelled = 'order_cancelled';

    /** The moment an order's move to `$to` is, or null for a move nobody is told about. */
    public static function forStatus(OrderStatus $to): ?self
    {
        return match ($to) {
            OrderStatus::Confirmed => self::OrderConfirmed,
            OrderStatus::Paid => self::PaymentReceived,
            OrderStatus::Shipped => self::OrderDispatched,
            OrderStatus::Delivered => self::OrderDelivered,
            OrderStatus::Cancelled => self::OrderCancelled,
            default => null,
        };
    }
}
