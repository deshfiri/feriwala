<?php

namespace App\Domain\Order\Actions;

use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;

/**
 * Delivery: the units dispatch committed are now sold (D34).
 *
 * This is a move between two buckets of units the Partner no longer has to offer —
 * processing to sold — not a second deduction: nothing leaves the Partner's
 * stock here, and `available` is untouched. Keyed by the order line, so a repeat
 * (a duplicate courier webhook, a re-run) moves nothing twice.
 */
class MarkPartnerStockSold
{
    public function __construct(
        protected PartnerStock $stock,
    ) {}

    public function handle(Order $order): void
    {
        // A storefront order, or the replacement an exchange sends (D35): both are
        // filled from, and consume, the Partner's own units. So does "Send my stock
        // to me", whose units leave the Partner's stock once they reach them.
        if (! self::consumesPartnerStock($order)) {
            return;
        }

        $toOwner = $order->shipsPartnerStock();

        foreach ($order->items()->with('stockReservation.partnerStock')->get() as $item) {
            $reservation = $item->stockReservation;

            if ($reservation === null || ! $reservation->isPartnerSourced() || $reservation->partnerStock === null) {
                continue;
            }

            try {
                $this->stock->move(
                    $reservation->partnerStock,
                    StockBucket::Processing,
                    $toOwner ? null : StockBucket::Sold,
                    $item->quantity,
                    PartnerStockMovementType::Adjustment,
                    new MovementContext(
                        reason: ($toOwner ? 'Sent to the Partner on ' : 'Delivered on ').$order->reference.'.',
                        sourceType: 'order_item',
                        sourceId: $item->id,
                        idempotencyKey: ($toOwner ? 'sent-to-owner:' : 'delivered-line:').$item->public_id,
                    ),
                );
            } catch (InventoryRefused) {
                // Nothing committed to move (never dispatched through the workflow): leave it.
            }
        }
    }

    /**
     * A partial delivery (D65): only the units the customer kept are sold. The
     * rest stay in processing until the parcel comes back and is received.
     * Keyed by the order line, so a correction moves nothing twice.
     *
     * @param  array<int, int>  $kept  units kept, by order line id
     */
    public function kept(Order $order, array $kept): void
    {
        if (! self::consumesPartnerStock($order)) {
            return;
        }

        $toOwner = $order->shipsPartnerStock();

        foreach ($order->items()->with('stockReservation.partnerStock')->get() as $item) {
            $quantity = min($item->quantity, $kept[$item->id] ?? 0);
            $reservation = $item->stockReservation;

            if ($quantity < 1 || $reservation === null || ! $reservation->isPartnerSourced() || $reservation->partnerStock === null) {
                continue;
            }

            try {
                $this->stock->move(
                    $reservation->partnerStock,
                    StockBucket::Processing,
                    $toOwner ? null : StockBucket::Sold,
                    $quantity,
                    PartnerStockMovementType::Adjustment,
                    new MovementContext(
                        reason: ($toOwner ? 'Partly sent to the Partner on ' : 'Partly delivered on ').$order->reference.'.',
                        sourceType: 'order_item',
                        sourceId: $item->id,
                        idempotencyKey: ($toOwner ? 'partly-sent-to-owner:' : 'partially-delivered-line:').$item->public_id,
                    ),
                );
            } catch (InventoryRefused) {
                // Nothing committed to move (never dispatched through the workflow): leave it.
            }
        }
    }

    /** Orders whose lines take, and so give up, the Partner's own units. */
    public static function consumesPartnerStock(Order $order): bool
    {
        return in_array($order->source, [OrderSource::Website, OrderSource::Exchange], true)
            || ($order->source === OrderSource::ErpWholesale && $order->shipsPartnerStock());
    }
}
