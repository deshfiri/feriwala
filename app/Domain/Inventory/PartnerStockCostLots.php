<?php

namespace App\Domain\Inventory;

use App\Domain\Inventory\Actions\OpenPartnerStockCostLots;
use App\Domain\Inventory\Data\MovementContext;
use App\Domain\Inventory\Data\WarehouseEvidence;
use App\Domain\Inventory\Enums\PartnerStockMovementType;
use App\Domain\Inventory\Enums\StockBucket;
use App\Domain\Inventory\Exceptions\InventoryRefused;
use App\Domain\Inventory\Models\PartnerStockCostLot;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Inventory\Models\PartnerStockLotMovement;
use App\Domain\Inventory\Models\PartnerStockMovement;
use App\Domain\Inventory\Models\PartnerStockTransfer;
use App\Domain\Inventory\Queries\PartnerStockWarehouseEvidence;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderReturnItem;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * First in, first out: what each unit of a Partner's own stock cost them.
 *
 * {@see PartnerStock::move()} hands every movement here, inside its own
 * transaction and with the stock row already locked, so the lots and the
 * `available` bucket can never drift apart:
 *
 *   - a paid purchase gives a new lot, costed from its own line;
 *   - setting units aside for an order takes them from the oldest lots that
 *     still have some, and records each lot and quantity against that hold;
 *   - giving the hold back returns exactly those units to exactly those lots;
 *   - a sold unit coming back onto the shelf goes back to a lot the sale took
 *     it from — the newest of them first;
 *   - anything else entering `available` has no purchase behind it, so it is a
 *     lot whose cost is unknown; anything else leaving takes the oldest first;
 *   - staff moving units to another Banij warehouse take them out of their lots
 *     as a sale would, and each slice becomes a lot of its own there
 *     ({@see transfer()}), with `available` untouched.
 *
 * **Costs are exact.** A lot's cost is its purchase line, net of discount and
 * excluding tax. The first `k` units issued from a lot cost that figure times
 * `k / purchased`, rounded half away from zero, and each issue costs the
 * difference between two such points — so the units of a lot always add back to
 * exactly what the line cost, and nothing is averaged.
 */
class PartnerStockCostLots
{
    public function __construct(
        protected PartnerStockWarehouseEvidence $warehouses,
        protected PartnerLotWarehouseScope $scope,
    ) {}

    /**
     * Follow one movement of a Partner's stock. Only movements into or out of
     * `available` touch a lot.
     */
    public function follow(
        PartnerStockItem $item,
        ?StockBucket $from,
        ?StockBucket $to,
        int $quantity,
        PartnerStockMovementType $type,
        MovementContext $context,
        PartnerStockMovement $movement,
    ): void {
        $intoAvailable = $to === StockBucket::Available;
        $outOfAvailable = $from === StockBucket::Available;

        if (! $intoAvailable && ! $outOfAvailable) {
            return;
        }

        $reservationId = $context->sourceType === 'stock_reservation' ? $context->sourceId : null;

        match (true) {
            $type === PartnerStockMovementType::PurchaseReceived => $this->receive($item, $quantity, $context, $movement),
            $outOfAvailable && $to === StockBucket::Reserved && $reservationId !== null => $this->allocate($item, $reservationId, $quantity, $movement),
            $intoAvailable && $from === StockBucket::Reserved && $reservationId !== null => $this->release($item, $reservationId, $quantity, $context, $movement),
            $intoAvailable && $context->orderItemId !== null => $this->returnToShelf($item, $context->orderItemId, $quantity, $context, $movement),
            $intoAvailable => $this->adjustIn($item, $quantity, $context, $movement),
            // A purchase taken back leaves from its own lot, not the oldest one.
            $type === PartnerStockMovementType::PurchaseReversed && $context->sourceType === 'order_item' && $context->sourceId !== null => $this->takeOutOfPurchase($item, $context->sourceId, $quantity, $context, $movement),
            default => $this->takeOut(
                $item,
                $quantity,
                $type === PartnerStockMovementType::PurchaseReversed ? PartnerStockLotMovement::TYPE_REVERSED : PartnerStockLotMovement::TYPE_ADJUSTED,
                $context,
                $movement,
            ),
        };
    }

    /**
     * What one hold took, lot by lot and net of anything given back, oldest lot
     * first.
     *
     * @return Collection<int, array{lot: PartnerStockCostLot, quantity: int, cost: Money|null}>
     */
    public function allocationsFor(int $reservationId): Collection
    {
        $rows = PartnerStockLotMovement::query()
            ->where('stock_reservation_id', $reservationId)
            ->whereIn('type', [PartnerStockLotMovement::TYPE_ALLOCATED, PartnerStockLotMovement::TYPE_RELEASED])
            ->get()
            ->groupBy('partner_stock_cost_lot_id');

        $lots = PartnerStockCostLot::query()->whereIn('id', $rows->keys())->get()->keyBy('id');

        /** @var Collection<int, array{lot: PartnerStockCostLot, quantity: int, cost: Money|null}> $allocations */
        $allocations = $rows
            ->map(function (Collection $movements, int $lotId) use ($lots) {
                /** @var PartnerStockCostLot $lot */
                $lot = $lots[$lotId];
                $quantity = -1 * (int) $movements->sum('quantity');
                $cost = null;

                if ($lot->cost_is_known) {
                    $cost = Money::zero(Currency::from($lot->currency_code));

                    foreach ($movements as $movement) {
                        $signed = $movement->cost ?? Money::zero($cost->currency);
                        $cost = $movement->quantity < 0 ? $cost->plus($signed) : $cost->minus($signed);
                    }
                }

                return ['lot' => $lot, 'quantity' => $quantity, 'cost' => $cost];
            })
            ->filter(fn (array $allocation) => $allocation['quantity'] > 0)
            ->sortBy(fn (array $allocation) => [$allocation['lot']->purchased_at->getTimestamp(), $allocation['lot']->id])
            ->values();

        return $allocations;
    }

    /**
     * What the sale of one line took, as {@see allocationsFor()}: by the hold that
     * stands for the line, which is not the one it was placed with once its order's
     * cancellation was taken back. Empty for a line nothing was set aside for.
     *
     * @return Collection<int, array{lot: PartnerStockCostLot, quantity: int, cost: Money|null}>
     */
    public function allocationsOf(OrderItem $line): Collection
    {
        $hold = OrderLineReservation::current($line);

        return $hold === null ? collect() : $this->allocationsFor($hold->id);
    }

    /**
     * What the units of one sale that were kept cost — every unit of the line
     * less the `$returned` that came back, those taken from the newest lots of
     * the sale first.
     *
     * Null when the cost cannot be proven: some units were never taken from a
     * lot (sold before lots existed), or came from a lot whose cost is unknown.
     */
    public function keptCost(OrderItem $line, int $returned): ?Money
    {
        $allocations = $this->allocationsOf($line);

        if ((int) $allocations->sum('quantity') !== $line->quantity) {
            return null;
        }

        $total = Money::zero($line->unit_price->currency);
        $toAttribute = max(0, $returned);

        // Newest lot first for what came back; the rest is what was kept.
        foreach ($allocations->reverse() as $allocation) {
            if ($allocation['cost'] === null) {
                return null;
            }

            $back = min($toAttribute, $allocation['quantity']);
            $toAttribute -= $back;

            $kept = $allocation['quantity'] - $back;
            $total = $total->plus($this->share($allocation['cost'], $allocation['quantity'], 0, $kept));
        }

        return $total;
    }

    /**
     * Units a paid purchase line gave. A line that cannot be found — a movement
     * written without its source — becomes a lot whose cost is unknown.
     */
    protected function receive(PartnerStockItem $item, int $quantity, MovementContext $context, PartnerStockMovement $movement): void
    {
        $line = $context->sourceType === 'order_item' && $context->sourceId !== null
            ? OrderItem::query()->with('order')->find($context->sourceId)
            : null;

        if ($line === null) {
            $this->adjustIn($item, $quantity, $context, $movement);

            return;
        }

        $net = $this->netCostOf($line);

        // The Banij warehouse the purchase was filled from -- its own allocation
        // or central-stock reservation -- where these units now sit. Left
        // unknown, for staff, unless exactly one warehouse is proven.
        $evidence = $this->warehouses->forPurchaseLine($line->id);

        $lot = PartnerStockCostLot::query()->firstOrCreate(
            ['source_order_item_id' => $line->id],
            [
                'business_account_id' => $item->business_account_id,
                'partner_stock_item_id' => $item->id,
                'product_id' => $item->product_id,
                'product_variant_id' => $item->product_variant_id,
                'warehouse_id' => $evidence->warehouse(),
                'warehouse_evidence' => $evidence->warehouse() === null ? null : $evidence->source,
                'source_order_id' => $line->order_id,
                'provenance' => PartnerStockCostLot::PROVENANCE_PURCHASE,
                'purchased_quantity' => $quantity,
                'remaining_quantity' => $quantity,
                'currency_code' => $net->currency->value,
                'net_cost' => $net,
                'unit_cost' => $this->share($net, $quantity, 0, 1),
                'cost_is_known' => true,
                'purchased_at' => $line->order->paid_at ?? CarbonImmutable::now(),
            ],
        );

        if (! $lot->wasRecentlyCreated) {
            return;
        }

        $this->record($lot, PartnerStockLotMovement::TYPE_RECEIVED, $quantity, $net, 'lot-received:'.$lot->id, $movement, $context);
    }

    /**
     * Move a transfer's units out of the oldest lots in its first warehouse and
     * into lots of their own in the second.
     *
     * Each slice leaves its lot exactly as a sale would take it -- the next units
     * in line, at exactly what they cost -- so the lots of a purchase still add
     * back to what it cost. The new lot keeps that cost and the purchase date, so
     * first in, first out is unchanged, and names the lot it left and the lot it
     * first came in with, so taking a cancelled purchase back still finds it.
     *
     * Called with the Partner's stock row already locked. `available` does not
     * change: the units only change warehouse.
     *
     * @throws InventoryRefused when the first warehouse's lots hold fewer free units
     */
    public function transfer(PartnerStockItem $item, PartnerStockTransfer $transfer): void
    {
        $lots = $this->openLots($item, $transfer->from_warehouse_id);
        $free = (int) $lots->sum('remaining_quantity');

        if ($free < $transfer->quantity) {
            throw InventoryRefused::partnerStockShort($free, $transfer->quantity);
        }

        $needed = $transfer->quantity;

        foreach ($lots as $lot) {
            if ($needed === 0) {
                break;
            }

            $take = min($needed, $lot->remaining_quantity);
            $cost = $this->issue($lot, $take);

            $moved = PartnerStockCostLot::create([
                'business_account_id' => $lot->business_account_id,
                'partner_stock_item_id' => $lot->partner_stock_item_id,
                'product_id' => $lot->product_id,
                'product_variant_id' => $lot->product_variant_id,
                'warehouse_id' => $transfer->to_warehouse_id,
                'warehouse_evidence' => WarehouseEvidence::SOURCE_STOCK_TRANSFER,
                'source_order_id' => $lot->source_order_id,
                'transferred_from_lot_id' => $lot->id,
                'origin_lot_id' => $lot->origin_lot_id ?? $lot->id,
                'provenance' => PartnerStockCostLot::PROVENANCE_TRANSFER,
                'purchased_quantity' => $take,
                'remaining_quantity' => $take,
                'currency_code' => $lot->currency_code,
                'net_cost' => $cost,
                'unit_cost' => $cost === null ? null : $this->share($cost, $take, 0, 1),
                'cost_is_known' => $cost !== null,
                'purchased_at' => $lot->purchased_at,
            ]);

            $context = new MovementContext(reason: $transfer->reason, actorId: $transfer->actor_id);

            $this->record($lot, PartnerStockLotMovement::TYPE_MOVED_OUT, -$take, $cost, 'lot-moved-out:'.$transfer->id.':'.$lot->id, null, $context, transferId: $transfer->id);
            $this->record($moved, PartnerStockLotMovement::TYPE_MOVED_IN, $take, $cost, 'lot-moved-in:'.$transfer->id.':'.$lot->id, null, $context, transferId: $transfer->id);

            $needed -= $take;
        }
    }

    /**
     * A purchase line's cost to the Partner: what they paid for the goods after
     * the line's discount, without the tax inside the price or added to it.
     */
    public function netCostOf(OrderItem $line): Money
    {
        return $line->line_subtotal->minus($line->discount)->minus($line->tax_included);
    }

    /**
     * Take units for a hold from the oldest lots that still have some.
     *
     * The stock row has already checked there are enough units; when the lots
     * hold fewer (units bought before lots existed and not yet opened), the hold
     * keeps the units it could take and the rest have no lot — their cost is then
     * unproven, which {@see keptCost()} reports rather than guesses.
     *
     * Inside a {@see PartnerLotWarehouseScope} -- a Storefront order placed
     * under the single-parcel model -- only that warehouse's lots are drawn, so
     * the hold is frozen to one warehouse. If they turn out short (another order
     * took them meanwhile), the hold is refused and its whole transaction rolls
     * back: never split across warehouses, and never held without lots, which
     * would leave the lots holding more than the Partner's available units.
     *
     * @throws InventoryRefused when the scoped warehouse's lots cannot cover the hold
     */
    protected function allocate(PartnerStockItem $item, int $reservationId, int $quantity, PartnerStockMovement $movement): void
    {
        $needed = $quantity;
        $warehouseId = $this->scope->current();

        foreach ($this->openLots($item, $warehouseId) as $lot) {
            if ($needed === 0) {
                break;
            }

            $take = min($needed, $lot->remaining_quantity);
            $cost = $this->issue($lot, $take);

            $this->record(
                $lot, PartnerStockLotMovement::TYPE_ALLOCATED, -$take, $cost,
                'lot-allocated:'.$reservationId.':'.$lot->id, $movement, reservationId: $reservationId,
            );

            $needed -= $take;
        }

        if ($warehouseId !== null && $needed > 0) {
            throw InventoryRefused::insufficient(StockBucket::Available, $quantity - $needed, $quantity);
        }
    }

    /**
     * A hold given back: every unit it took goes back to the lot it came from.
     * Units it held without a lot (set aside before lots existed) come back as
     * units whose cost is unknown.
     */
    protected function release(PartnerStockItem $item, int $reservationId, int $quantity, MovementContext $context, PartnerStockMovement $movement): void
    {
        $allocations = $this->allocationsFor($reservationId);
        $withoutLot = $quantity - (int) $allocations->sum('quantity');

        if ($withoutLot > 0) {
            $this->adjustIn($item, $withoutLot, $context, $movement);
        }

        foreach ($allocations as $allocation) {
            /** @var PartnerStockCostLot $lot */
            $lot = PartnerStockCostLot::query()->lockForUpdate()->findOrFail($allocation['lot']->id);
            $lot->forceFill(['remaining_quantity' => $lot->remaining_quantity + $allocation['quantity']])->save();

            $this->record(
                $lot, PartnerStockLotMovement::TYPE_RELEASED, $allocation['quantity'], $allocation['cost'],
                'lot-released:'.$reservationId.':'.$lot->id, $movement, reservationId: $reservationId,
            );
        }
    }

    /**
     * Sold units back on the shelf: to the lots the sale took them from, newest
     * first, never more to a lot than the sale took from it. Units of a sale that
     * took nothing from a lot come back with no cost known.
     *
     * A lot names where its units physically are, so a return received at a
     * different Banij warehouse than its lot's does not go back into that lot:
     * it becomes a lot of its own at the receiving warehouse, whose cost is then
     * unknown, rather than making the original lot claim units it no longer holds.
     */
    protected function returnToShelf(PartnerStockItem $item, int $orderItemId, int $quantity, MovementContext $context, PartnerStockMovement $movement): void
    {
        $line = OrderItem::query()->find($orderItemId);
        $left = $quantity;

        // Where staff received the returned goods, when a return recorded it.
        $receivedAt = $line === null ? null : OrderReturnItem::query()
            ->where('order_item_id', $line->id)
            ->whereNotNull('warehouse_id')
            ->latest('id')
            ->value('warehouse_id');

        if ($line !== null) {
            $alreadyBack = PartnerStockLotMovement::query()
                ->where('order_item_id', $line->id)
                ->where('type', PartnerStockLotMovement::TYPE_RETURNED)
                ->get()
                ->groupBy('partner_stock_cost_lot_id')
                ->map(fn (Collection $rows) => (int) $rows->sum('quantity'));

            foreach ($this->allocationsOf($line)->reverse() as $allocation) {
                if ($left === 0) {
                    break;
                }

                $lotId = $allocation['lot']->id;
                $back = (int) ($alreadyBack[$lotId] ?? 0);
                $give = min($left, $allocation['quantity'] - $back);

                $lotWarehouse = $allocation['lot']->getAttribute('warehouse_id');

                if ($give <= 0 || ($receivedAt !== null && $lotWarehouse !== null && (int) $lotWarehouse !== (int) $receivedAt)) {
                    continue;
                }

                /** @var PartnerStockCostLot $lot */
                $lot = PartnerStockCostLot::query()->lockForUpdate()->findOrFail($lotId);
                $lot->forceFill(['remaining_quantity' => $lot->remaining_quantity + $give])->save();

                $cost = $allocation['cost'] === null ? null : $this->share($allocation['cost'], $allocation['quantity'], $back, $back + $give);

                $this->record(
                    $lot, PartnerStockLotMovement::TYPE_RETURNED, $give, $cost,
                    'lot-returned:'.$movement->id.':'.$lot->id, $movement, $context, orderItemId: $line->id,
                );

                $left -= $give;
            }
        }

        if ($left > 0) {
            $this->adjustIn($item, $left, $context, $movement, $receivedAt === null ? null : (int) $receivedAt);
        }
    }

    /**
     * Units entering `available` with no purchase behind them: a lot of their
     * own, whose cost is unknown -- held at `$receivedAt` when staff recorded the
     * warehouse that received them, otherwise unproven.
     */
    protected function adjustIn(PartnerStockItem $item, int $quantity, MovementContext $context, PartnerStockMovement $movement, ?int $receivedAt = null): void
    {
        $key = 'lot-adjusted-in:'.$movement->id;

        if (PartnerStockLotMovement::query()->where('idempotency_key', $key)->exists()) {
            return;
        }

        $lot = PartnerStockCostLot::create([
            'business_account_id' => $item->business_account_id,
            'partner_stock_item_id' => $item->id,
            'product_id' => $item->product_id,
            'product_variant_id' => $item->product_variant_id,
            'warehouse_id' => $receivedAt,
            'warehouse_evidence' => $receivedAt === null ? null : WarehouseEvidence::SOURCE_RETURN_RECEIPT,
            'provenance' => PartnerStockCostLot::PROVENANCE_ADJUSTMENT,
            'purchased_quantity' => $quantity,
            'remaining_quantity' => $quantity,
            'currency_code' => Currency::base()->value,
            'net_cost' => null,
            'unit_cost' => null,
            'cost_is_known' => false,
            'purchased_at' => CarbonImmutable::now(),
        ]);

        $this->record($lot, PartnerStockLotMovement::TYPE_ADJUSTED, $quantity, null, $key, $movement, $context);
    }

    /**
     * Units leaving `available` for no sale: the oldest lots first.
     */
    protected function takeOut(PartnerStockItem $item, int $quantity, string $type, MovementContext $context, PartnerStockMovement $movement): void
    {
        $needed = $quantity;

        foreach ($this->openLots($item) as $lot) {
            if ($needed === 0) {
                break;
            }

            $take = min($needed, $lot->remaining_quantity);
            $cost = $this->issue($lot, $take);

            $this->record($lot, $type, -$take, $cost, 'lot-out:'.$movement->id.':'.$lot->id, $movement, $context);

            $needed -= $take;
        }
    }

    /**
     * Take back the units one purchase gave, from that purchase's own lot and the
     * lots its units were moved into, so the lots left behind still hold what the
     * Partner paid for the units they kept. A purchase from before lots existed
     * takes them from the units that were on the shelf then, never from a later
     * purchase's. Anything those lots no longer hold leaves oldest lot first, as
     * any other removal does.
     */
    protected function takeOutOfPurchase(PartnerStockItem $item, int $orderItemId, int $quantity, MovementContext $context, PartnerStockMovement $movement): void
    {
        $needed = $quantity;
        $lots = $this->purchaseLots($item, $orderItemId);

        if ($this->purchasesFromBeforeLots($item)->has($orderItemId)) {
            $lots = $lots->concat($this->lotsFromBefore($item));
        }

        foreach ($lots as $lot) {
            if ($needed === 0) {
                break;
            }

            $take = min($needed, $lot->remaining_quantity);
            $cost = $this->issue($lot, $take);

            $this->record($lot, PartnerStockLotMovement::TYPE_REVERSED, -$take, $cost, 'lot-out:'.$movement->id.':'.$lot->id, $movement, $context);

            $needed -= $take;
        }

        if ($needed > 0) {
            $this->takeOut($item, $needed, PartnerStockLotMovement::TYPE_REVERSED, $context, $movement);
        }
    }

    /**
     * How many of the units one purchase line gave are surely still unused.
     *
     * Its own lot says so, with the lots its units were moved into. A purchase
     * from before lots existed has a lot that never held anything, because which
     * of its units were sold was not recorded ({@see OpenPartnerStockCostLots}).
     * What is certain is how many units from before lots are still on the shelf:
     * even if every unit gone since were this purchase's, what is left beyond the
     * other such purchases' units is still its own (found 2026-12-17: such a
     * purchase always counted as used, and could never be cancelled).
     */
    public function unusedOf(PartnerStockItem $item, int $orderItemId, bool $lock = true): int
    {
        $own = (int) $this->purchaseLots($item, $orderItemId, $lock)->sum('remaining_quantity');
        $earlier = $this->purchasesFromBeforeLots($item);

        if (! $earlier->has($orderItemId)) {
            return $own;
        }

        $others = (int) $earlier->except([$orderItemId])->sum();
        $shelf = (int) $this->lotsFromBefore($item, $lock)->sum('remaining_quantity');

        return $own + max(0, min((int) $earlier->get($orderItemId), $shelf - $others));
    }

    /**
     * Whether one purchase line's units came before lots existed, so no record
     * says which sales took them.
     */
    public function isFromBeforeLots(PartnerStockItem $item, int $orderItemId): bool
    {
        return $this->purchasesFromBeforeLots($item)->has($orderItemId);
    }

    /**
     * The purchase lines that gave this stock row units before lots existed, with
     * how many of each are still the Partner's: what it gave, less what was taken
     * back. Their lots were written afterwards, so nothing was ever received into
     * them.
     *
     * @return Collection<int, int<0, max>> units by order line
     */
    protected function purchasesFromBeforeLots(PartnerStockItem $item): Collection
    {
        $lots = PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->where('provenance', PartnerStockCostLot::PROVENANCE_PURCHASE)
            ->whereDoesntHave('movements', fn ($movements) => $movements->where('type', PartnerStockLotMovement::TYPE_RECEIVED))
            ->get(['id', 'source_order_item_id', 'purchased_quantity']);

        $back = $lots->isEmpty() ? collect() : PartnerStockMovement::query()
            ->where('partner_stock_item_id', $item->id)
            ->where('type', PartnerStockMovementType::PurchaseReversed->value)
            ->where('source_type', 'order_item')
            ->whereIn('source_id', $lots->pluck('source_order_item_id'))
            ->groupBy('source_id')
            ->selectRaw('source_id, SUM(quantity) AS units')
            ->pluck('units', 'source_id');

        return $lots->mapWithKeys(fn (PartnerStockCostLot $lot) => [
            (int) $lot->source_order_item_id => max(0, $lot->purchased_quantity - (int) ($back[$lot->source_order_item_id] ?? 0)),
        ]);
    }

    /**
     * The lots still holding units that came before lots existed, oldest first:
     * those on the shelf when lots began, those then held for an order and given
     * back since, and the lots either were moved into.
     *
     * A unit sold before lots and returned since is left out: its lot does not
     * say which purchase it came from, so it proves nothing.
     *
     * @return Collection<int, PartnerStockCostLot>
     */
    protected function lotsFromBefore(PartnerStockItem $item, bool $lock = true): Collection
    {
        $givenBack = PartnerStockMovement::query()
            ->select('id')
            ->where('partner_stock_item_id', $item->id)
            ->whereIn('type', [PartnerStockMovementType::ReservationReleased->value, PartnerStockMovementType::ReservationExpired->value]);

        $origins = PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->where(fn ($query) => $query
                ->where('provenance', PartnerStockCostLot::PROVENANCE_OPENING)
                ->orWhere(fn ($adjusted) => $adjusted
                    ->where('provenance', PartnerStockCostLot::PROVENANCE_ADJUSTMENT)
                    ->whereHas('movements', fn ($movements) => $movements
                        ->where('type', PartnerStockLotMovement::TYPE_ADJUSTED)
                        ->where('quantity', '>', 0)
                        ->whereIn('partner_stock_movement_id', $givenBack))))
            ->pluck('id');

        return PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->where(fn ($query) => $query->whereIn('id', $origins)->orWhereIn('origin_lot_id', $origins))
            ->where('remaining_quantity', '>', 0)
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    /**
     * The lots still holding units of one purchase line: its own lot first, then
     * every lot its units were moved into, locked.
     *
     * @return Collection<int, PartnerStockCostLot>
     */
    public function purchaseLots(PartnerStockItem $item, int $orderItemId, bool $lock = true): Collection
    {
        $origin = PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->where('source_order_item_id', $orderItemId)
            ->value('id');

        if ($origin === null) {
            return new Collection;
        }

        return PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->where(fn ($query) => $query->where('id', $origin)->orWhere('origin_lot_id', $origin))
            ->where('remaining_quantity', '>', 0)
            ->orderByRaw('CASE WHEN id = ? THEN 0 ELSE 1 END', [$origin])
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    /**
     * The lots of one stock row that still hold units, oldest first, locked --
     * only one warehouse's when `$warehouseId` is given.
     *
     * @return Collection<int, PartnerStockCostLot>
     */
    protected function openLots(PartnerStockItem $item, ?int $warehouseId = null): Collection
    {
        return PartnerStockCostLot::query()
            ->where('partner_stock_item_id', $item->id)
            ->when($warehouseId !== null, fn ($query) => $query->where('warehouse_id', $warehouseId))
            ->where('remaining_quantity', '>', 0)
            ->orderBy('purchased_at')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    /**
     * Take `$quantity` units out of a locked lot, and say what they cost.
     */
    protected function issue(PartnerStockCostLot $lot, int $quantity): ?Money
    {
        $cost = $lot->cost_is_known && $lot->net_cost !== null
            ? $this->share($lot->net_cost, $lot->purchased_quantity, $lot->issued_quantity, $lot->issued_quantity + $quantity)
            : null;

        $lot->forceFill([
            'remaining_quantity' => $lot->remaining_quantity - $quantity,
            'issued_quantity' => $lot->issued_quantity + $quantity,
        ])->save();

        return $cost;
    }

    /**
     * What units `$from`..`$to` of `$units` cost, when all `$units` together cost
     * `$whole`: the difference of two cumulative points, each `$whole × k / $units`
     * rounded half away from zero. Consecutive shares therefore always add back
     * to exactly `$whole`.
     */
    public function share(Money $whole, int $units, int $from, int $to): Money
    {
        return $this->point($whole, $units, $to)->minus($this->point($whole, $units, $from));
    }

    protected function point(Money $whole, int $units, int $k): Money
    {
        if ($k === 0) {
            return Money::zero($whole->currency);
        }

        $exact = bcdiv(bcmul($whole->toDecimal(), (string) $k, 2), (string) $units, 20);

        return Money::fromDecimal($exact, $whole->currency);
    }

    protected function record(
        PartnerStockCostLot $lot,
        string $type,
        int $quantity,
        ?Money $cost,
        string $key,
        ?PartnerStockMovement $movement,
        ?MovementContext $context = null,
        ?int $reservationId = null,
        ?int $orderItemId = null,
        ?int $transferId = null,
    ): void {
        PartnerStockLotMovement::query()->firstOrCreate(
            ['idempotency_key' => $key],
            [
                'partner_stock_cost_lot_id' => $lot->id,
                'partner_stock_item_id' => $lot->partner_stock_item_id,
                'type' => $type,
                'quantity' => $quantity,
                'currency_code' => $lot->currency_code,
                'cost' => $cost,
                'stock_reservation_id' => $reservationId,
                'order_item_id' => $orderItemId,
                'partner_stock_movement_id' => $movement?->id,
                'partner_stock_transfer_id' => $transferId,
                'reason' => $context?->reason,
                'actor_id' => $context?->actorId,
            ],
        );
    }
}
