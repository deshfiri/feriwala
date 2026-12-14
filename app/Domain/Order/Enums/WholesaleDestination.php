<?php

namespace App\Domain\Order\Enums;

/**
 * Where an ERP wholesale purchase goes, chosen at checkout (D34, amended
 * 2026-12-14 by the Project Owner).
 *
 * Stamped once on the order and never changed. An order placed before the
 * choice existed has none and is handled as it always was.
 */
enum WholesaleDestination: string
{
    /**
     * Kept at Banij Warehouse as the Partner's own stock: My Products, sold
     * through their storefront, never shipped to them by this order.
     */
    case Warehouse = 'warehouse';

    /** Delivered to the Partner's address: an ordinary purchase, not their stock. */
    case Address = 'address';

    public function label(): string
    {
        return __('wholesale.checkout.destination.'.$this->value.'.label');
    }

    public function storesStock(): bool
    {
        return $this === self::Warehouse;
    }
}
