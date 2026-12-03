<?php

namespace App\Domain\Risk\Queries;

use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderStatusChange;

/**
 * Whether a customer proved the number on an order is theirs (D47), read from
 * the order's own history: the note left when they entered the code they were
 * sent. A shop that asks for no code leaves a different one.
 */
class CustomerVerification
{
    public const BY_CODE = ['orders.notes.cod_confirmed', 'orders.notes.cod_confirmed_held'];

    public const VERIFIED = 'verified';

    public const WAITING = 'waiting';

    public const PAID = 'paid';

    public const BY_PARTNER = 'by_partner';

    public const NOT_ASKED = 'not_asked';

    public const NOT_VERIFIED = 'not_verified';

    public function byCode(Order $order): bool
    {
        return OrderStatusChange::query()
            ->where('order_id', $order->id)
            ->whereIn('public_note', self::BY_CODE)
            ->exists();
    }

    /** One word for how the order stands. */
    public function of(Order $order): string
    {
        return match (true) {
            $this->byCode($order) => self::VERIFIED,
            $order->status === OrderStatus::CustomerVerificationPending => self::WAITING,
            ! $order->isCashOnDelivery() => $order->paid_at !== null ? self::PAID : self::NOT_VERIFIED,
            str_starts_with((string) $order->storefront_order_reference, 'PO-') => self::BY_PARTNER,
            OrderStatusChange::query()
                ->where('order_id', $order->id)
                ->whereIn('public_note', ['orders.notes.cod_confirmed_without_code', 'orders.notes.held_for_review'])
                ->exists() => self::NOT_ASKED,
            default => self::NOT_VERIFIED,
        };
    }

    /**
     * How many of these orders were confirmed with a code.
     *
     * @param  list<int>  $orderIds
     */
    public function timesVerified(array $orderIds): int
    {
        return $orderIds === [] ? 0 : OrderStatusChange::query()
            ->whereIn('order_id', $orderIds)
            ->whereIn('public_note', self::BY_CODE)
            ->distinct()
            ->count('order_id');
    }
}
