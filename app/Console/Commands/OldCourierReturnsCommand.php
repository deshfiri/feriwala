<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Order\Actions\TrackCourierReturn;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderDeliveryOutcome;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Queries\BoughtVendorGoods;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierStockMovement;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * `php artisan courier-returns:bought-goods` — goods Banij bought from a vendor that a courier
 * brought back before 2026-12-29, when they did not go into Banij's stock (D131, amended then):
 *
 *   - **in the vendor's stock**: checkout's vendor got them back, though it was paid for them.
 *   - **counted nowhere**: staff had chosen the vendor, and only Banij's own units were put back.
 *   - **never expected back**: nothing of Banij's was set aside for the line, so its goods were
 *     not on any return. They may still be with the courier.
 *
 * It only reads. What is really on the shelf is for a person to count before a figure is
 * changed. No names are shown: the output is kept in a log others can open.
 */
class OldCourierReturnsCommand extends Command
{
    protected $signature = 'courier-returns:bought-goods';

    protected $description = 'List goods Banij bought from a vendor that came back from a courier and are not in Banij\'s stock (read only)';

    public function handle(): int
    {
        $rows = [];
        $extra = 0;
        $missing = 0;

        OrderItem::query()
            ->whereIn('id', SupplierFulfilmentCommitment::query()
                ->whereNotNull('order_item_id')
                ->whereHas('receipt', fn ($receipt) => $receipt->where('approved_quantity', '>', 0))
                ->select('order_item_id'))
            ->with('order')
            ->chunkById(200, function (Collection $items) use (&$rows, &$extra, &$missing): void {
                foreach ($items as $item) {
                    $vendorOrders = BoughtVendorGoods::bought($item);
                    $found = $vendorOrders->isEmpty() ? null : $this->wrong($item, $vendorOrders);

                    if ($found === null) {
                        continue;
                    }

                    $extra += $found['extra'];
                    $missing += $found['missing'];
                    $rows[] = [
                        $item->order->reference,
                        $found['return']->courierReturn->reference ?? '—',
                        $found['return']?->courierReturn->received_at?->toDateString() ?? '—',
                        $item->sku,
                        $vendorOrders->pluck('reference')->implode(', '),
                        $found['return'] === null ? '—' : $found['return']->restocked_quantity.' good, '.$found['return']->damaged_quantity.' damaged',
                        $found['extra'],
                        $found['missing'],
                        $item->order->delivery_status->label(),
                        $found['what'],
                    ];
                }
            });

        if ($rows === []) {
            $this->components->info('No goods Banij bought are missing from its stock after a courier return. Nothing was changed.');

            return self::SUCCESS;
        }

        $this->table(['Order', 'Return', 'Received', 'SKU', 'Vendor order', 'Counted in', 'Too many at vendor', 'Missing at Banij', 'Order is', 'What happened'], $rows);
        $this->components->twoColumnDetail('Order lines to look at', (string) count($rows));
        $this->components->twoColumnDetail('Units too many in vendors\' stock', (string) $extra);
        $this->components->twoColumnDetail('Units missing from Banij\'s stock', (string) $missing);
        $this->components->info('Read only: nothing was changed. Count the shelf before correcting a figure.');

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, SupplierFulfilmentCommitment>  $vendorOrders
     * @return array{return: CourierReturnItem|null, extra: int, missing: int, what: string}|null
     */
    protected function wrong(OrderItem $item, Collection $vendorOrders): ?array
    {
        $supplied = min((int) $item->quantity, (int) $vendorOrders->sum(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->receipt->approved_quantity ?? 0));
        // Went into Banij's stock when the order ended: only the vendor's figure can be wrong.
        $kept = (int) $vendorOrders->filter(fn (SupplierFulfilmentCommitment $vendorOrder) => KeepApprovedGoods::wasKept($vendorOrder))
            ->sum(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->receipt->approved_quantity ?? 0);

        /** @var Collection<int, CourierReturnItem> $received */
        $received = CourierReturnItem::query()
            ->with('courierReturn')
            ->where('order_item_id', $item->id)
            ->whereRaw('restocked_quantity + damaged_quantity > 0')
            ->whereHas('courierReturn', fn ($return) => $return->where('status', CourierReturnStatus::Received->value))
            ->orderBy('id')
            ->get();

        if ($received->isEmpty()) {
            $units = max(0, min($supplied, $this->unitsNotKept($item)) - $kept);

            return $units > 0 && $this->neverExpected($item)
                ? ['return' => null, 'extra' => 0, 'missing' => $units, 'what' => 'never expected back: look for them, or ask the courier']
                : null;
        }

        [$withVendor, $last] = $this->withVendor($item->order, $received);

        if ($last !== null) {
            return $withVendor > 0
                ? ['return' => $last, 'extra' => $withVendor, 'missing' => max(0, min($withVendor, $supplied) - $kept), 'what' => 'put in the vendor\'s stock']
                : null;
        }

        if ($received->contains(fn (CourierReturnItem $line) => StockMovement::query()->where('idempotency_key', 'like', 'courier-return-item:'.$line->public_id.':%:bought:%')->exists())) {
            return null;
        }

        // Sent again since or not, they were left out once: what went out again was Banij's own.
        /** @var CourierReturnItem $first */
        $first = $received->first();
        $counted = $first->restocked_quantity + $first->damaged_quantity;
        $ofWarehouse = min($counted, $first->quantity_sent - min($first->quantity_sent, $supplied));
        $units = max(0, $counted - $ofWarehouse - $kept);

        return $units > 0 ? ['return' => $first, 'extra' => 0, 'missing' => $units, 'what' => 'counted nowhere'] : null;
    }

    /**
     * What the line's returns put into a vendor's stock, less what was sent again from it, and
     * the last return that did. No return where none did.
     *
     * @param  Collection<int, CourierReturnItem>  $received
     * @return array{int, CourierReturnItem|null}
     */
    protected function withVendor(Order $order, Collection $received): array
    {
        $units = 0;
        $last = null;

        foreach ($received as $line) {
            $in = (int) SupplierStockMovement::query()->whereIn('idempotency_key', [
                'courier-return-item:'.$line->public_id.':available',
                'courier-return-item:'.$line->public_id.':damaged',
            ])->sum('moved_quantity');

            if ($in < 1) {
                continue;
            }

            $last = $line;
            $units += $in - (int) SupplierStockMovement::query()
                ->where('idempotency_key', 'like', 'redelivery:'.$order->public_id.':%:'.$line->public_id)
                ->sum('moved_quantity');
        }

        return [$units, $last];
    }

    /** The parcel did not reach the customer, and no return waits for this line. */
    protected function neverExpected(OrderItem $item): bool
    {
        $order = $item->order;

        return in_array($order->delivery_status, TrackCourierReturn::OPENS, true)
            && $order->shipments()->exists()
            && ! $order->deliveryStatusHistory()->where('new_status', OrderDeliveryStatus::Delivered->value)->exists()
            && ! CourierReturnItem::query()->where('order_item_id', $item->id)
                ->whereHas('courierReturn', fn ($return) => $return->whereIn('status', [CourierReturnStatus::WaitingForParcel->value, CourierReturnStatus::Received->value]))
                ->exists();
    }

    /** All of the line, or what the customer did not keep of it. Nothing while nobody recorded what was kept. */
    protected function unitsNotKept(OrderItem $item): int
    {
        if ($item->order->delivery_status !== OrderDeliveryStatus::PartiallyDelivered) {
            return (int) $item->quantity;
        }

        $kept = OrderDeliveryOutcome::query()->where('order_id', $item->order_id)->orderByDesc('revision')->first()?->kept_quantities;

        return $kept === null ? 0 : max(0, (int) $item->quantity - (int) ($kept[$item->id] ?? $item->quantity));
    }
}
