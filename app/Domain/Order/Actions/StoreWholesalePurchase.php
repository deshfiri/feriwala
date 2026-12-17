<?php

namespace App\Domain\Order\Actions;

use App\Domain\Inventory\Actions\ReceivePartnerPurchase;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\StockLedger;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Support\StatusHistory\StatusChange;

/**
 * A paid wholesale purchase kept at Banij Warehouse becomes the Partner's own
 * stock and ends as Stored, instead of being shipped (D34, amended 2026-12-14).
 *
 * Called by {@see ConfirmOrderPayment} under its lock on the order, once the
 * units are credited to the Partner ({@see ReceivePartnerPurchase}).
 * Banij's own stock records them as sold to the Partner: they leave
 * `processing` for `sold` under a key, so they are no longer counted as Banij's
 * while they stay on its shelves as the Partner's. The Partner's stock lots say
 * which warehouse holds them.
 *
 * Idempotent: an order already Stored is left as it is.
 */
class StoreWholesalePurchase
{
    public function __construct(
        protected StockLedger $ledger,
    ) {}

    public function handle(Order $order): void
    {
        if ($order->source !== OrderSource::ErpWholesale
            || $order->wholesale_destination?->storesStock() !== true
            || $order->status !== OrderStatus::Paid) {
            return;
        }

        $this->markStored(
            $order,
            StatusChange::bySystem('Paid and kept at Banij Warehouse as the Partner\'s own stock.', 'orders.notes.stored'),
            OrderStatusChangeSource::PaymentGateway,
        );
    }

    /**
     * Record a paid purchase's units as sold to the Partner and end it as
     * Stored. Also used for a purchase from before the checkout asked, kept at
     * Banij on the owner's decision ({@see KeepLegacyPurchaseStored}).
     */
    public function markStored(Order $order, StatusChange $change, OrderStatusChangeSource $source): void
    {
        foreach ($order->items()->with('stockReservation')->get() as $item) {
            // The line's own hold, or the one set aside again for it (a paid order let go on after a hold).
            $reservation = OrderLineReservation::current($item);
            $held = $reservation !== null && $reservation->stock_item_id !== null && $reservation->status === StockReservationStatus::Committed
                // Its units not put back on sale since: those are not the Partner's to have.
                && ! GiveBackOrderStock::wasReturned($reservation)
                ? [$reservation]
                // Nothing of its own: the parts staff picked from warehouses hold its units (2026-12-17).
                : OrderLineReservation::partPicks($item)->all();

            foreach ($held as $hold) {
                /** @var StockItem $stock */
                $stock = StockItem::query()->findOrFail($hold->stock_item_id);

                $this->ledger->move(
                    $stock,
                    StockBucket::Processing,
                    StockBucket::Sold,
                    $hold->quantity,
                    StockMovementType::Adjustment,
                    new MovementContext(
                        reason: $order->reference.': sold to the Partner, kept at Banij Warehouse.',
                        sourceType: 'stock_reservation',
                        sourceId: $hold->id,
                        idempotencyKey: 'wholesale-stored:'.$hold->id,
                    ),
                );
            }
        }

        $order->moveTo(OrderStatus::Stored, $change, $source);
    }
}
