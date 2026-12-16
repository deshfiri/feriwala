<?php

namespace App\Domain\Order\Exceptions;

use RuntimeException;

/**
 * A Store Order move the workflow does not allow, refused before anything is written.
 */
class StoreOrderRefused extends RuntimeException
{
    public static function notStoreOrder(): self
    {
        return new self(__('store_orders.refused.not_store_order'));
    }

    public static function wrongStep(string $action, string $current): self
    {
        return new self(__('store_orders.refused.wrong_step', ['action' => $action, 'current' => $current]));
    }

    /**
     * Packed waits for the parcel's label (D50).
     */
    public static function labelFirst(): self
    {
        return new self(__('store_orders.refused.label_first'));
    }

    public static function reasonRequired(): self
    {
        return new self(__('store_orders.refused.reason_required'));
    }

    public static function cannotCancelNow(): self
    {
        return new self(__('store_orders.refused.cannot_cancel_now'));
    }

    /** First the parcel, then the order: staff cancel it with the courier, everybody else asks them. */
    public static function courierHoldsParcel(bool $byStaff): self
    {
        return new self(__($byStaff ? 'orders.wholesale_cancel.courier_booked' : 'store_orders.refused.courier_booked'));
    }

    public static function notYetDispatched(): self
    {
        return new self(__('store_orders.refused.not_yet_dispatched'));
    }

    /** No payment link for an order that is not waiting to be paid online, or whose time ran out (D68). */
    public static function notAwaitingPayment(): self
    {
        return new self(__('store_orders.refused.not_awaiting_payment'));
    }

    /** Neither SMS nor email can reach the customer (D68). */
    public static function noWayToSendLink(): self
    {
        return new self(__('store_orders.refused.no_way_to_send_link'));
    }

    public static function stockNotHeld(string $sku): self
    {
        return new self(__('store_orders.refused.stock_not_held', ['sku' => $sku]));
    }
}
