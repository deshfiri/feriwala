<?php

namespace App\Domain\Inventory\Queries;

use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;

/**
 * What became of a wholesale purchase that gave a Partner units of their own:
 * kept at Banij Warehouse, or shipped to the Partner as well.
 *
 * Before the checkout asked (My Products plan, release B), every paid purchase
 * was credited to the Partner's stock **and** went through the regular
 * fulfilment to their address. Decision 4 of the plan (approved 2026-12-14):
 * the units of a purchase actually delivered to the Partner come out of their
 * stock; a purchase never shipped stays, as stored. This says which is which,
 * from the order's own delivery track. Read-only.
 */
class PartnerPurchaseOutcome
{
    /** Chosen at checkout: kept at Banij Warehouse. */
    public const STORED = 'stored';

    /** Never left Banij: kept as stored (decision 4). */
    public const NOT_SHIPPED = 'not_shipped';

    /** Delivered to the Partner: the units are with them, not at Banij. */
    public const DELIVERED = 'delivered';

    public const PARTLY_DELIVERED = 'partly_delivered';

    public const ON_THE_WAY = 'on_the_way';

    /** Shipped, then failed or returned to Banij. */
    public const CAME_BACK = 'came_back';

    /** Not from a purchase line: opening stock, units added by staff, or no lot at all. */
    public const UNKNOWN = 'unknown';

    /** @var array<int, string> */
    protected array $byLine = [];

    public function forOrder(Order $order): string
    {
        if ($order->wholesale_destination === WholesaleDestination::Warehouse) {
            return self::STORED;
        }

        return match ($order->delivery_status) {
            OrderDeliveryStatus::Delivered => self::DELIVERED,
            OrderDeliveryStatus::PartiallyDelivered => self::PARTLY_DELIVERED,
            OrderDeliveryStatus::CourierAssigned, OrderDeliveryStatus::Shipped,
            OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery => self::ON_THE_WAY,
            OrderDeliveryStatus::FailedDelivery, OrderDeliveryStatus::ReturnRequested,
            OrderDeliveryStatus::Returned, OrderDeliveryStatus::Refunded => self::CAME_BACK,
            default => self::NOT_SHIPPED,
        };
    }

    /**
     * The purchase a lot's units came from, followed back through any move
     * between warehouses.
     */
    public function forLot(PartnerStockCostLot $lot): string
    {
        $origin = $lot->origin_lot_id === null ? $lot : PartnerStockCostLot::query()->find($lot->origin_lot_id);

        if ($origin?->provenance !== PartnerStockCostLot::PROVENANCE_PURCHASE || $origin->source_order_item_id === null) {
            return self::UNKNOWN;
        }

        return $this->byLine[$origin->source_order_item_id] ??= $this->forLine($origin->source_order_item_id);
    }

    /** Whether the Partner's units of this outcome are at Banij, so their own. */
    public static function isAtBanij(string $outcome): bool
    {
        return in_array($outcome, [self::STORED, self::NOT_SHIPPED], true);
    }

    /** A plain label for a report. */
    public static function label(string $outcome): string
    {
        return match ($outcome) {
            self::STORED => 'Warehoused (chosen at checkout)',
            self::NOT_SHIPPED => 'Never shipped',
            self::DELIVERED => 'Delivered to the Partner',
            self::PARTLY_DELIVERED => 'Partly delivered',
            self::ON_THE_WAY => 'On the way',
            self::CAME_BACK => 'Came back to Banij',
            default => 'Not from a purchase',
        };
    }

    protected function forLine(int $orderItemId): string
    {
        $order = OrderItem::query()->with('order')->find($orderItemId)?->order;

        return $order instanceof Order ? $this->forOrder($order) : self::UNKNOWN;
    }
}
