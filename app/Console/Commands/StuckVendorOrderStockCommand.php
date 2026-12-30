<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Enums\StockAdjustmentKind;
use App\Domain\Inventory\Models\StockItem;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Models\StockReservation;
use App\Domain\Order\Actions\ReleaseUnitsVendorReplaced;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\OrderDeliveryStatusChange;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Order\Queries\OrderLineReservation;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * `php artisan vendor-orders:stuck-stock` — Banij's own units that never left the shelf and are
 * still not on sale: a vendor's goods went to the customer in their place, and the order was
 * over before 2026-12-30, when such units began to go back as the parcel leaves (D131,
 * {@see ReleaseUnitsVendorReplaced}).
 *
 * Only orders that will not put them back by themselves. One still on its way, not delivered,
 * or whose parcel is still expected does so at its next step, and is only counted.
 *
 * Units {@see OldCourierReturnsCommand} lists as counted nowhere are left out: goods that came
 * back were taken for Banij's own, so that many of the hold did go back. The two lists
 * together say what is missing, and no unit is in both.
 *
 * It only reads. What is really on the shelf is for a person to count before a figure is
 * changed. No names are shown: the output is kept in a log others can open.
 */
class StuckVendorOrderStockCommand extends Command
{
    /** Where nothing more is recorded that would put the units back. */
    private const OVER = [
        OrderDeliveryStatus::Delivered,
        OrderDeliveryStatus::PartiallyDelivered,
        OrderDeliveryStatus::ReturnRequested,
        OrderDeliveryStatus::Returned,
        OrderDeliveryStatus::Refunded,
        OrderDeliveryStatus::Cancelled,
    ];

    protected $signature = 'vendor-orders:stuck-stock';

    protected $description = 'List Banij\'s own units still set aside for delivered orders a vendor supplied instead (read only)';

    public function handle(): int
    {
        /** @var list<array{item: OrderItem, hold: StockReservation, units: int, left: CarbonImmutable}> $stuck */
        $stuck = [];
        $settling = 0;

        OrderItem::query()
            ->whereNull('superseded_by_revision_id')
            ->whereIn('id', SupplierFulfilmentCommitment::query()
                ->whereNotNull('order_item_id')
                ->whereHas('receipt', fn ($receipt) => $receipt->where('approved_quantity', '>', 0))
                ->select('order_item_id'))
            ->with('order')
            ->chunkById(200, function (Collection $items) use (&$stuck, &$settling): void {
                foreach ($items as $item) {
                    $left = $this->leftOn($item);
                    $hold = OrderLineReservation::current($item);
                    $units = $left === null || $hold === null ? 0 : $this->units($item, $hold);

                    if ($units < 1) {
                        continue;
                    }

                    if ($this->settlesItself($item)) {
                        $settling += $units;
                    } else {
                        $stuck[] = ['item' => $item, 'hold' => $hold, 'units' => $units, 'left' => $left];
                    }
                }
            });

        if ($stuck === []) {
            $this->components->info('No units of Banij\'s own are stuck on an order a vendor supplied. Nothing was changed.');
        } else {
            $this->orders($stuck);
            $this->products($stuck);
            $this->components->twoColumnDetail('Order lines to look at', (string) count($stuck));
            $this->components->twoColumnDetail('Units stuck', (string) array_sum(array_column($stuck, 'units')));
        }

        if ($settling > 0) {
            $this->components->twoColumnDetail('Units that go back by themselves, at the next step of their parcel', (string) $settling);
        }

        if ($stuck !== []) {
            $this->components->info('Read only: nothing was changed. Count the shelf before correcting a figure.');
        }

        return self::SUCCESS;
    }

    /** @param  list<array{item: OrderItem, hold: StockReservation, units: int, left: CarbonImmutable}>  $stuck */
    protected function orders(array $stuck): void
    {
        $this->table(['Order', 'Delivered', 'Order is', 'SKU', 'Vendor order', 'Ordered', 'Stuck', 'Go back to'], array_map(fn (array $line): array => [
            $line['item']->order->reference,
            $this->movedOn($line['item'], [OrderDeliveryStatus::Delivered, OrderDeliveryStatus::PartiallyDelivered])?->toDateString() ?? '—',
            $line['item']->order->delivery_status->label(),
            $line['item']->sku,
            BoughtVendorGoods::bought($line['item'])->pluck('reference')->implode(', '),
            $line['item']->quantity,
            $line['units'],
            $line['hold']->stock_allocation_id === null ? 'on sale' : 'set aside for the business',
        ], $stuck));
    }

    /**
     * What each shelf shows now, and would with these units back.
     *
     * @param  list<array{item: OrderItem, hold: StockReservation, units: int, left: CarbonImmutable}>  $stuck
     */
    protected function products(array $stuck): void
    {
        $lines = collect($stuck)->groupBy(fn (array $line): int => (int) $line['hold']->stock_item_id);
        $shelves = StockItem::withTrashed()->with('warehouse')->whereKey($lines->keys())->orderBy('id')->get();
        $short = [];
        $rows = [];

        foreach ($shelves as $shelf) {
            /** @var Collection<int, array{item: OrderItem, hold: StockReservation, units: int, left: CarbonImmutable}> $here */
            $here = $lines->get($shelf->id);
            $units = (int) $here->sum('units');
            $sku = $here->first()['item']->sku ?? '—';
            $rows[] = [
                $sku,
                $shelf->warehouse->code,
                $shelf->available,
                $shelf->processing,
                $units,
                $shelf->available + (int) $here->whereNull('hold.stock_allocation_id')->sum('units'),
                $this->receivedByHand($shelf, $here->min('left')),
            ];

            if ($shelf->processing < $units) {
                $short[] = $sku;
            }
        }

        $this->table(['SKU', 'Warehouse', 'On sale now', 'In processing now', 'Stuck', 'On sale with them back', 'Added by hand since'], $rows);

        if ($short !== []) {
            $this->components->warn('Fewer in processing than the units listed: '.implode(', ', $short).'. Its figures were changed another way, so look at its history first.');
        }
    }

    /**
     * How many units of the line's hold a vendor's replaced and are still not back. As many as
     * Banij approved of the vendor's went out, less those a parcel received before 2026-12-29
     * gave back as if they were Banij's own.
     */
    protected function units(OrderItem $item, StockReservation $hold): int
    {
        if (! BoughtVendorGoods::banijHoldStands($item)) {
            return 0;
        }

        $supplied = min((int) $item->quantity, $hold->quantity, (int) BoughtVendorGoods::bought($item)
            ->reject(fn (SupplierFulfilmentCommitment $vendorOrder) => KeepApprovedGoods::wasKept($vendorOrder))
            ->sum(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->receipt->approved_quantity ?? 0));

        $first = $this->firstReceived($item);

        if ($first === null) {
            return $supplied;
        }

        // Received since 2026-12-29: what never left went back on sale with it.
        if (StockMovement::query()->where('idempotency_key', 'like', 'courier-return-item:'.$first->public_id.':never-left%')->exists()) {
            return 0;
        }

        $counted = $first->restocked_quantity + $first->damaged_quantity;
        $ownWithIt = min($counted, $first->quantity_sent - min($first->quantity_sent, $supplied));

        return max(0, $supplied - ($counted - $ownWithIt));
    }

    /** The first time any of the line came back with a parcel and was counted in. */
    protected function firstReceived(OrderItem $item): ?CourierReturnItem
    {
        return CourierReturnItem::query()
            ->where('order_item_id', $item->id)
            ->whereRaw('restocked_quantity + damaged_quantity > 0')
            ->whereHas('courierReturn', fn ($return) => $return->where('status', CourierReturnStatus::Received->value))
            ->orderBy('id')
            ->first();
    }

    /**
     * Its parcel still moves, or is still expected: recording that puts the units back. Not
     * once one was counted in as Banij's own: from then on the line's hold is what went out.
     */
    protected function settlesItself(OrderItem $item): bool
    {
        if ($this->firstReceived($item) !== null) {
            return false;
        }

        return ! in_array($item->order->delivery_status, self::OVER, true)
            || CourierReturnItem::query()
                ->where('order_item_id', $item->id)
                ->whereHas('courierReturn', fn ($return) => $return->where('status', CourierReturnStatus::WaitingForParcel->value))
                ->exists();
    }

    /** When the parcel first left. Null while it has not: the units are rightly set aside until then. */
    protected function leftOn(OrderItem $item): ?CarbonImmutable
    {
        return $this->movedOn($item, [
            OrderDeliveryStatus::Shipped,
            OrderDeliveryStatus::InTransit,
            OrderDeliveryStatus::OutForDelivery,
            OrderDeliveryStatus::Delivered,
            OrderDeliveryStatus::PartiallyDelivered,
            OrderDeliveryStatus::FailedDelivery,
        ]);
    }

    /** @param  list<OrderDeliveryStatus>  $statuses */
    protected function movedOn(OrderItem $item, array $statuses): ?CarbonImmutable
    {
        /** @var OrderDeliveryStatusChange|null $change */
        $change = $item->order->deliveryStatusHistory()
            ->whereIn('new_status', array_map(fn (OrderDeliveryStatus $status) => $status->value, $statuses))
            ->first();

        return $change?->changed_at;
    }

    /** Units staff received into the warehouse by hand since: some may have made up for these. */
    protected function receivedByHand(StockItem $shelf, CarbonImmutable $since): int
    {
        return (int) StockMovement::query()
            ->where('stock_item_id', $shelf->id)
            ->where('source_type', 'stock_adjustment')
            ->whereNull('from_bucket')
            ->where('to_bucket', StockAdjustmentKind::Receive->destination()?->value)
            ->where('occurred_at', '>=', $since)
            ->sum('quantity');
    }
}
