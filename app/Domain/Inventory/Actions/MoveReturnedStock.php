<?php

namespace App\Domain\Inventory\Actions;

use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockAllocation;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Inventory\Models\Warehouse;
use App\Domain\Inventory\StockLedger;
use Illuminate\Database\DatabaseManager;

/**
 * Count units just given back at the Banij warehouse that really holds them.
 *
 * A cancelled purchase's units go back to the warehouse they were first taken
 * from. Staff may have moved them to another one since, as the Partner's own
 * stock ({@see TransferPartnerStock}), which central stock never hears of: the
 * units were sold. Left there, the first warehouse would offer units it does not
 * have, and the other would not offer units it does (found 2026-12-17).
 *
 * Nothing is lost or made: each unit leaves one warehouse's count and enters the
 * other's, in the caller's transaction, both through the stock ledger under keys.
 * Units set aside for a business stay set aside for it, at the new warehouse. A
 * warehouse since switched off is still where its units are, so they are counted
 * there, and it sells nothing.
 *
 * They stay at the first warehouse, as before, where the other one's record of
 * the product was deleted: bringing it back would count again what staff removed.
 */
class MoveReturnedStock
{
    public function __construct(
        protected DatabaseManager $database,
        protected StockLedger $ledger,
    ) {}

    /**
     * Lock every stock row the units will leave or enter, across all the lines of
     * an order, before any of them moves: begun and locked in one order, so two
     * cancellations moving units opposite ways never wait on each other.
     *
     * @param  list<array{returned: list<StockReservation>, moved: list<array{from: int, to: int, units: int}>}>  $lines
     */
    public function lock(array $lines): void
    {
        $moves = [];
        $rows = [];

        foreach ($lines as $line) {
            array_push($moves, ...$this->plan($line['returned'], $line['moved']));

            foreach ($line['returned'] as $reservation) {
                $rows[] = $reservation->stock_item_id;
            }
        }

        usort($moves, fn (array $a, array $b) => [$a['from']->product_id, $a['from']->product_variant_id, $a['to']] <=> [$b['from']->product_id, $b['from']->product_variant_id, $b['to']]);

        foreach ($moves as $move) {
            $rows[] = $this->rowIn($move['to'], $move['from'])?->id;
        }

        StockItem::query()->whereIn('id', array_unique(array_filter($rows)))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @param  list<StockReservation>  $returned  one line's holds on central stock, whose units are back
     * @param  list<array{from: int, to: int, units: int}>  $moved  the line's units staff had moved, by warehouse
     */
    public function handle(array $returned, array $moved, string $reason, ?int $actorId = null): void
    {
        $this->database->transaction(function () use ($returned, $moved, $reason, $actorId) {
            foreach ($this->plan($returned, $moved) as $move) {
                $to = $this->rowIn($move['to'], $move['from']);

                if ($to !== null) {
                    $this->move($move['reservation'], $move['from'], $to, $move['units'], $reason, $actorId);
                }
            }
        });
    }

    /**
     * Which units to count elsewhere: those that went back to the warehouse staff
     * moved them out of, never more than went back there.
     *
     * @param  list<StockReservation>  $returned
     * @param  list<array{from: int, to: int, units: int}>  $moved
     * @return list<array{reservation: StockReservation, from: StockItem, to: int, units: int}>
     */
    protected function plan(array $returned, array $moved): array
    {
        $moves = [];

        foreach ($returned as $reservation) {
            $from = $reservation->item;
            $left = $reservation->quantity;

            // A Product deleted for good leaves a row that names none, so there is
            // nothing to find in the other warehouse.
            if ($from === null || $from->product_id === null) {
                continue;
            }

            $byWarehouse = [];

            foreach ($moved as $index => $units) {
                $take = $units['from'] === $from->warehouse_id ? min($units['units'], $left) : 0;

                if ($take > 0) {
                    $byWarehouse[$units['to']] = ($byWarehouse[$units['to']] ?? 0) + $take;
                    $moved[$index]['units'] -= $take;
                    $left -= $take;
                }
            }

            foreach ($byWarehouse as $warehouseId => $units) {
                $moves[] = ['reservation' => $reservation, 'from' => $from, 'to' => $warehouseId, 'units' => $units];
            }
        }

        return $moves;
    }

    /** The same product's row in the other warehouse, begun where there is none; null when it was deleted. */
    protected function rowIn(int $warehouseId, StockItem $from): ?StockItem
    {
        $row = StockItem::query()->withTrashed()->firstOrCreate([
            'warehouse_id' => $warehouseId,
            'product_id' => $from->product_id,
            'product_variant_id' => $from->product_variant_id,
        ]);

        return $row->trashed() ? null : $row;
    }

    protected function move(StockReservation $reservation, StockItem $from, StockItem $to, int $units, string $reason, ?int $actorId): void
    {
        $bucket = $reservation->stock_allocation_id === null ? StockBucket::Available : StockBucket::Allocated;
        $key = 'stock-returned-elsewhere:'.$reservation->id.':'.$to->warehouse_id;
        $context = fn (string $side, string $note) => new MovementContext(
            reason: $reason.' '.$note,
            actorId: $actorId,
            sourceType: 'stock_reservation',
            sourceId: $reservation->id,
            idempotencyKey: $key.':'.$side,
        );

        $out = $this->ledger->move($from, $bucket, null, $units, StockMovementType::Adjustment, $context('out', 'The units are in '.$this->name($to->warehouse_id).'.'));
        $this->ledger->move($to, null, $bucket, $units, StockMovementType::Adjustment, $context('in', 'Moved here earlier from '.$this->name($from->warehouse_id).'.'));

        if ($reservation->stock_allocation_id === null || ! $out->wasRecentlyCreated) {
            return;
        }

        /** @var StockAllocation $setAside */
        $setAside = StockAllocation::query()->lockForUpdate()->findOrFail($reservation->stock_allocation_id);
        $setAside->forceFill(['quantity' => $setAside->quantity - $units])->save();

        $there = StockAllocation::query()->firstOrCreate(
            ['stock_item_id' => $to->id, 'business_account_id' => $setAside->business_account_id],
            ['quantity' => 0],
        );
        $there->forceFill(['quantity' => $there->quantity + $units])->save();
    }

    protected function name(int $warehouseId): string
    {
        return (string) Warehouse::query()->whereKey($warehouseId)->value('name');
    }
}
