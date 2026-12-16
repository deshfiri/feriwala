<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockLotMovement;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\PartnerStock;
use App\Domain\Inventory\PartnerStockCostLots;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use Illuminate\Database\DatabaseManager;

/**
 * Take back the units a paid wholesale purchase gave the Partner, because the
 * purchase stopped counting: the business cancelled it and was refunded.
 *
 * {@see ReceivePartnerPurchase} credits every paid line to the Partner's own
 * stock; a cancelled purchase must take exactly those units back, or the
 * Partner keeps units it was refunded for while the same units go back on sale
 * centrally (found 2026-12-14).
 *
 * All or nothing, under locks on the Partner's stock rows and the purchase's
 * own lots: a purchase whose units are no longer all unused — held for an
 * order, on their way, sold, back or damaged — is refused, and nothing moves.
 * Each line leaves its own lot under the key `wholesale-reversal:{line}`, so a
 * repeat moves nothing.
 */
class ReversePartnerPurchase
{
    public function __construct(
        protected DatabaseManager $database,
        protected PartnerStock $stock,
        protected PartnerStockCostLots $lots,
    ) {}

    /**
     * Each line's credit, how many of its units are still unused, whether it is
     * from before lots existed (so no record says who took the rest), and whether
     * it was already taken back. Reads only.
     *
     * @return list<array{item: OrderItem, row: int, credited: int, unused: int, before_lots: bool, reversed: bool}>
     */
    public function lines(Order $order, bool $lock = false): array
    {
        if ($order->source !== OrderSource::ErpWholesale) {
            return [];
        }

        $lines = [];

        foreach ($order->items()->get() as $item) {
            $credit = PartnerStockMovement::query()->where('idempotency_key', self::creditKey($item))->first();

            if (! $credit instanceof PartnerStockMovement || $credit->quantity < 1) {
                continue;
            }

            $row = PartnerStockItem::query()
                ->when($lock, fn ($query) => $query->lockForUpdate())
                ->find($credit->partner_stock_item_id);
            $hasLot = PartnerStockCostLot::query()->where('source_order_item_id', $item->id)->exists();

            // Unused: still on the shelf, and still in this purchase's own lot
            // when it has one -- or in a lot staff moved its units into, in
            // another warehouse -- since a sale takes the oldest lot first. One
            // from before lots existed counts what is proven still there.
            $unused = min($credit->quantity, $row instanceof PartnerStockItem ? $row->available : 0);

            if ($hasLot && $row instanceof PartnerStockItem) {
                $unused = min($unused, $this->lots->unusedOf($row, $item->id, $lock));
            }

            $lines[] = [
                'item' => $item,
                'row' => $credit->partner_stock_item_id,
                'credited' => $credit->quantity,
                'unused' => $unused,
                'before_lots' => $hasLot && $row instanceof PartnerStockItem && $this->lots->isFromBeforeLots($row, $item->id),
                'reversed' => PartnerStockMovement::query()->where('idempotency_key', self::reversalKey($item))->exists(),
            ];
        }

        return $lines;
    }

    /**
     * @return int how many units this call took back
     *
     * @throws InventoryRefused when some of the purchase's units are in use
     */
    public function handle(Order $order, ?int $actorId, string $reason): int
    {
        return $this->database->transaction(function () use ($order, $actorId, $reason) {
            $lines = array_filter($this->lines($order, lock: true), fn (array $line) => ! $line['reversed']);

            $byRow = [];

            foreach ($lines as $line) {
                if ($line['unused'] < $line['credited']) {
                    throw InventoryRefused::purchaseInUse();
                }

                $byRow[$line['row']] = ($byRow[$line['row']] ?? 0) + $line['credited'];
            }

            // Two lines of the same product share one stock row: together they
            // must still be on the shelf, not just each on its own.
            foreach ($byRow as $rowId => $credited) {
                if ((PartnerStockItem::query()->find($rowId)->available ?? 0) < $credited) {
                    throw InventoryRefused::purchaseInUse();
                }
            }

            $taken = 0;

            foreach ($lines as $line) {
                /** @var OrderItem $item */
                $item = $line['item'];

                $taken += $this->stock->reverse(
                    $order->businessAccount,
                    (int) $item->product_id,
                    $item->product_variant_id,
                    $line['credited'],
                    new MovementContext(
                        reason: $reason,
                        actorId: $actorId,
                        sourceType: 'order_item',
                        sourceId: $item->id,
                        idempotencyKey: self::reversalKey($item),
                    ),
                );
            }

            return $taken;
        });
    }

    /**
     * Which of the units {@see handle()} took back staff had moved: for each line,
     * how many left which warehouse and where they are now. Reads only.
     *
     * Only a recorded move counts, never a lot's warehouse alone: that can be one
     * staff picked as the line's source while Banij's stock left another.
     *
     * @return array<int, list<array{from: int, to: int, units: int}>>
     */
    public function movedUnits(Order $order): array
    {
        $moved = [];

        foreach ($order->items()->get() as $item) {
            $taken = PartnerStockLotMovement::query()
                ->with('lot')
                ->where('type', PartnerStockLotMovement::TYPE_REVERSED)
                ->whereIn('partner_stock_movement_id', PartnerStockMovement::query()->where('idempotency_key', self::reversalKey($item))->select('id'))
                ->orderBy('id')
                ->get();

            foreach ($taken as $movement) {
                $lot = $movement->lot;
                $from = $lot->origin_lot_id === null ? null : PartnerStockCostLot::query()->find($lot->origin_lot_id)?->warehouse_id;

                if ($from !== null && $lot->warehouse_id !== null && $lot->warehouse_id !== $from) {
                    $moved[$item->id][] = ['from' => $from, 'to' => $lot->warehouse_id, 'units' => -$movement->quantity];
                }
            }
        }

        return $moved;
    }

    /** The key {@see ReceivePartnerPurchase} credits a line under. */
    public static function creditKey(OrderItem $item): string
    {
        return 'wholesale-line:'.$item->public_id;
    }

    public static function reversalKey(OrderItem $item): string
    {
        return 'wholesale-reversal:'.$item->public_id;
    }
}
