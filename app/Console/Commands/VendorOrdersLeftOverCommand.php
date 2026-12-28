<?php

namespace App\Console\Commands;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Models\OrderItemAllocation;
use App\Domain\Supplier\Actions\WithdrawLeftOverCommitments;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * `php artisan vendor-orders:left-over` — the vendor orders that something left behind before
 * 2026-12-29, when an order that ended did not reach its vendor (D131, amended then):
 *
 *   - **nobody needs it**: the order ended or changed, and the vendor could still prepare it.
 *     The hourly sweep withdraws these ({@see WithdrawLeftOverCommitments}).
 *   - **its payment was cancelled though Banij has the goods**: the vendor is not paid for what
 *     Banij approves. For staff: this moves money, so nothing does it by itself.
 *   - **nothing is set aside for it**: a vendor's ready stock staff gave to a line was only
 *     kept for a few minutes, and may be sold to somebody else before it is handed over.
 *   - **its line comes from elsewhere too**: staff chose another source while checkout's vendor
 *     still had the line, so both would supply it.
 *
 * It only reads.
 */
class VendorOrdersLeftOverCommand extends Command
{
    protected $signature = 'vendor-orders:left-over';

    protected $description = 'List vendor orders that were left behind: not needed any more, not going to be paid, or not kept in stock (read only)';

    public function handle(): int
    {
        $found = [
            'nobody needs it: the hourly sweep withdraws it' => $this->leftOver(),
            'its payment was cancelled, though Banij has the goods: for staff' => $this->unpaid(),
            'nothing is set aside for it at the vendor' => $this->notSetAside(),
            'its line comes from another source as well' => $this->doubled(),
        ];
        $rows = [];

        foreach ($found as $what => $vendorOrders) {
            foreach ($vendorOrders as $vendorOrder) {
                $rows[] = [
                    $vendorOrder->reference,
                    $vendorOrder->offer->supplier->business_name,
                    $vendorOrder->orderItem->order->reference ?? '—',
                    $vendorOrder->orderItem?->order->stage->label() ?? '—',
                    $vendorOrder->created_at?->toDateString() ?? '—',
                    $vendorOrder->quantity.' x '.($vendorOrder->suppliedItem()['rate']?->toDecimal() ?? '—'),
                    $vendorOrder->receipt === null
                        ? $vendorOrder->status->label()
                        : sprintf('%s, Banij approved %d', $vendorOrder->status->label(), $vendorOrder->receipt->approved_quantity),
                    $what,
                ];
            }
        }

        if ($rows === []) {
            $this->components->info('No vendor order was left behind.');

            return self::SUCCESS;
        }

        $this->table(['Vendor order', 'Vendor', 'Order', 'Order is', 'Given on', 'Goods', 'Vendor order is', 'What is wrong'], $rows);
        $this->components->info(sprintf('%s. Nothing was changed.', implode(', ', array_map(
            fn (string $what, array $vendorOrders): string => count($vendorOrders).' '.strtok($what, ':,'),
            array_keys($found), $found,
        ))));

        return self::SUCCESS;
    }

    /** @return list<SupplierFulfilmentCommitment> */
    protected function leftOver(): array
    {
        return $this->listed($this->vendorOrders()->leftOver());
    }

    /** @return list<SupplierFulfilmentCommitment> */
    protected function unpaid(): array
    {
        $withBanij = $this->vendorOrders()->whereIn('status', [
            FulfilmentCommitmentStatus::HandedOver->value,
            FulfilmentCommitmentStatus::UnderVerification->value,
            FulfilmentCommitmentStatus::Approved->value,
        ]);

        return array_values(array_filter($this->listed($withBanij), function (SupplierFulfilmentCommitment $vendorOrder): bool {
            $payable = $vendorOrder->findPayable();

            return $payable !== null && $payable->isPaidOnApproval() && $payable->status === PayableStatus::Cancelled;
        }));
    }

    /** @return list<SupplierFulfilmentCommitment> */
    protected function notSetAside(): array
    {
        return $this->listed($this->vendorOrders()->withVendor()->whereHas('allocation', fn (Builder $allocation) => $allocation
            ->where('status', AllocationStatus::Active->value)
            ->whereHas('reservation', fn (Builder $hold) => $hold
                ->whereNotNull('supplier_offer_stock_id')
                ->whereNotIn('status', [StockReservationStatus::Active->value, StockReservationStatus::Committed->value]))));
    }

    /** @return list<SupplierFulfilmentCommitment> */
    protected function doubled(): array
    {
        return $this->listed($this->vendorOrders()->withVendor()
            ->whereNull('order_item_allocation_id')
            ->whereIn('order_item_id', OrderItemAllocation::query()->where('status', AllocationStatus::Active->value)->select('order_item_id')));
    }

    /** @return Builder<SupplierFulfilmentCommitment> */
    protected function vendorOrders(): Builder
    {
        return SupplierFulfilmentCommitment::query()
            ->with(['offer.supplier', 'offer.product', 'offer.variant', 'orderItem.order', 'allocation', 'receipt', 'stockOrderPayable'])
            ->orderBy('id');
    }

    /**
     * @param  Builder<SupplierFulfilmentCommitment>  $vendorOrders
     * @return list<SupplierFulfilmentCommitment>
     */
    protected function listed(Builder $vendorOrders): array
    {
        return array_values($vendorOrders->get()->all());
    }
}
