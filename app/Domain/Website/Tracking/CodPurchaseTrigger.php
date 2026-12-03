<?php

namespace App\Domain\Website\Tracking;

/**
 * When a cash-on-delivery order counts as a purchase.
 *
 * An online order is a purchase when its payment arrives, always. A
 * cash-on-delivery order has three honest moments — placed, confirmed by the
 * customer, delivered and paid for — and which one the shop's ads optimise for
 * is a business choice. The other moments are still reported, under their own
 * names, never as a second purchase.
 */
enum CodPurchaseTrigger: string
{
    case Placed = 'placed';
    case Confirmed = 'confirmed';
    case Delivered = 'delivered';

    public static function default(): self
    {
        return self::Confirmed;
    }
}
