<?php

namespace App\Domain\Order\Actions;

use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Models\User;
use Illuminate\Log\LogManager;

/**
 * Banij's own units set aside for a line go back on sale where goods it bought from a
 * vendor left in their place (D131, found 2026-12-29: they stayed set aside for good once
 * the order was delivered).
 *
 * **When the parcel leaves**, not before: until then staff may give the line to another
 * source, and Banij's own units are what it falls back on. And not on delivery, which may
 * be days later or never. As many as the vendor's that went, so a line a vendor supplied
 * part of keeps the rest of its hold: those units did leave.
 *
 * **Once for each hold, and for good.** The movement's key says so, and everything that
 * gives a hold back leaves these units out ({@see GiveBackOrderStock::replacedUnits()}).
 * From then on the vendor's goods are counted as themselves, whether the parcel fails, is
 * sent again, is cancelled or comes back ({@see BoughtVendorGoods}). So every later
 * delivery move may ask again, which also settles a parcel that was out before this began.
 */
class ReleaseUnitsVendorReplaced
{
    public function __construct(
        protected GiveBackOrderStock $stock,
        protected LogManager $log,
    ) {}

    /** Within the caller's transaction, with the order locked. */
    public function handle(Order $order, ?User $actor): void
    {
        $order->items()->with('stockReservation')->get()
            ->filter(fn (OrderItem $item) => BoughtVendorGoods::banijHoldStands($item))
            ->map(fn (OrderItem $item) => ['hold' => OrderLineReservation::current($item), 'units' => BoughtVendorGoods::unitsWithParcel($item)])
            // The same order whoever asks, so two parcels never wait for each other's stock.
            ->sortBy(fn (array $replaced) => $replaced['hold']?->stock_item_id)
            ->each(function (array $replaced) use ($order, $actor): void {
                if ($replaced['hold'] !== null && $replaced['units'] > 0) {
                    $this->release($replaced['hold'], min($replaced['units'], $replaced['hold']->quantity), $order, $actor);
                }
            });
    }

    protected function release(StockReservation $hold, int $units, Order $order, ?User $actor): void
    {
        try {
            $this->stock->toItsOwner($hold, StockBucket::Processing, new MovementContext(
                reason: $order->reference.': set aside for a line a vendor supplied, and still on the shelf.',
                actorId: $actor?->id,
                sourceType: 'stock_reservation',
                sourceId: $hold->id,
                idempotencyKey: GiveBackOrderStock::replacedKey($hold),
            ), $units);
        } catch (InventoryRefused $refused) {
            // The warehouse's figures were changed by hand: staff put them right. The parcel
            // is on its way all the same, and its status is never refused for it.
            $this->log->channel('supplier')->error('Units a vendor\'s goods replaced could not go back on sale', [
                'order' => $order->reference,
                'reservation' => $hold->reference,
                'units' => $units,
                'refused' => $refused->getMessage(),
            ]);
        }
    }
}
