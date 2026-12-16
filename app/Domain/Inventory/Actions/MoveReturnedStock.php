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
 */
class MoveReturnedStock
{
    public function __construct(
        protected DatabaseManager $database,
        protected StockLedger $ledger,
    ) {}

    /**
     * Lock every stock row the units will leave or enter, across all the lines of
     * an order, before any of them moves: always in one order, so two
     * cancellations moving units opposite ways never wait on each other.
     *
     * @param  list<array{returned: list<StockReservation>, kept: array<int, int>}>  $lines
     */
    public function lock(array $lines): void
    {
        $rows = [];

        foreach ($lines as $line) {
            $moves = $this->plan($line['returned'], $line['kept']);

            foreach ($moves as $move) {
                $rows[] = $this->rowIn($move['to'], $move['from'])->id;
            }

            foreach ($line['returned'] as $reservation) {
                $rows[] = $reservation->stock_item_id;
            }
        }

        StockItem::query()->whereIn('id', array_unique($rows))->orderBy('id')->lockForUpdate()->get(['id']);
    }

    /**
     * @param  list<StockReservation>  $returned  one line's holds on central stock, whose units are back
     * @param  array<int, int>  $kept  where the line's units are known to be: how many, by warehouse
     */
    public function handle(array $returned, array $kept, string $reason, ?int $actorId = null): void
    {
        $this->database->transaction(function () use ($returned, $kept, $reason, $actorId) {
            foreach ($this->plan($returned, $kept) as $move) {
                $this->move($move['reservation'], $move['from'], $this->rowIn($move['to'], $move['from']), $move['units'], $reason, $actorId);
            }
        });
    }

    /**
     * Which units to count elsewhere: those known to be in a warehouse other than
     * the one they went back to. Units in no known warehouse stay where they are.
     *
     * @param  list<StockReservation>  $returned
     * @param  array<int, int>  $kept
     * @return list<array{reservation: StockReservation, from: StockItem, to: int, units: int}>
     */
    protected function plan(array $returned, array $kept): array
    {
        $left = [];

        foreach ($returned as $index => $reservation) {
            $home = (int) $reservation->item?->warehouse_id;
            $stay = min($kept[$home] ?? 0, $reservation->quantity);
            $left[$index] = $reservation->quantity - $stay;
            $kept[$home] = ($kept[$home] ?? 0) - $stay;
        }

        ksort($kept);
        $moves = [];

        foreach ($returned as $index => $reservation) {
            $from = $reservation->item;

            // A Product deleted for good leaves a row that names none, so there is
            // nothing to find in the other warehouse.
            if ($from === null || $from->product_id === null) {
                continue;
            }

            foreach ($kept as $warehouseId => $units) {
                $take = min($units, $left[$index]);

                if ($take > 0 && $warehouseId !== $from->warehouse_id) {
                    $moves[] = ['reservation' => $reservation, 'from' => $from, 'to' => $warehouseId, 'units' => $take];
                    $kept[$warehouseId] -= $take;
                    $left[$index] -= $take;
                }
            }
        }

        return $moves;
    }

    /** The same product's row in the other warehouse, begun or brought back where there is none. */
    protected function rowIn(int $warehouseId, StockItem $from): StockItem
    {
        $row = StockItem::query()->withTrashed()->firstOrCreate([
            'warehouse_id' => $warehouseId,
            'product_id' => $from->product_id,
            'product_variant_id' => $from->product_variant_id,
        ]);

        if ($row->trashed()) {
            $row->restore();
        }

        return $row;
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
