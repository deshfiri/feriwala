<?php

namespace App\Domain\Order\Actions;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Inventory\StockReservations;
use App\Domain\Order\Exceptions\StoreOrderRefused;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\OrderLineReservation;

/**
 * At handover, the Partner's own units an order has been holding become units
 * on their way: each line's reservation is committed, exactly once.
 *
 * A reservation already committed is skipped — that is how a repeat is safe —
 * and one that ended any other way means the units are gone, so the handover
 * is refused rather than shipping goods nobody holds. Used by a storefront
 * order's Dispatch step and by "Send my stock to me" (2026-12-15).
 */
class CommitPartnerStockAtDispatch
{
    public function __construct(
        protected StockReservations $reservations,
    ) {}

    /**
     * @throws StoreOrderRefused
     */
    public function handle(Order $order): void
    {
        foreach ($order->items()->with('stockReservation')->get() as $item) {
            // The line's own reservation, or the stock set aside again for it.
            $reservation = OrderLineReservation::current($item);

            if ($reservation === null || ! $reservation->isPartnerSourced()) {
                continue;
            }

            if ($reservation->status === StockReservationStatus::Committed) {
                continue;
            }

            if ($reservation->status !== StockReservationStatus::Active) {
                throw StoreOrderRefused::stockNotHeld($item->sku);
            }

            $this->reservations->commit($reservation);
        }
    }
}
