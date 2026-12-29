<?php

namespace App\Domain\Order\Queries;

use App\Domain\Inventory\Enums\StockReservationStatus;
use App\Domain\Order\Actions\GiveBackOrderStock;
use App\Domain\Order\Actions\ReleaseUnitsVendorReplaced;
use App\Domain\Order\Enums\AllocationStatus;
use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Models\CourierReturnItem;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Order\Models\OrderRedelivery;
use App\Domain\Supplier\Actions\KeepApprovedGoods;
use App\Domain\Supplier\Enums\PayableStatus;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The goods Banij bought from a vendor for an order line (D131): its check approved them,
 * so the vendor is paid for them and they are Banij's. They go from the check to the
 * customer without passing through a warehouse, so no stock figure counts them until
 * their parcel comes back.
 *
 * Only the units Banij approved. Never those of a payment on the rule before D131, which
 * delivery earns: they are the vendor's until then.
 */
class BoughtVendorGoods
{
    /**
     * The vendor orders whose goods Banij bought for the line, wherever the goods are now.
     *
     * @return Collection<int, SupplierFulfilmentCommitment>
     */
    public static function bought(OrderItem $item): Collection
    {
        return SupplierFulfilmentCommitment::query()
            ->with(['receipt', 'allocation', 'offer'])
            ->where('order_item_id', $item->id)
            ->whereHas('receipt', fn ($receipt) => $receipt->where('approved_quantity', '>', 0))
            ->orderBy('id')
            ->get()
            ->filter(function (SupplierFulfilmentCommitment $vendorOrder): bool {
                $payable = $vendorOrder->findPayable();

                return $payable?->isPaidOnApproval() === true
                    && $payable->status !== PayableStatus::Cancelled
                    && ($vendorOrder->allocation === null || $vendorOrder->allocation->status === AllocationStatus::Active);
            })
            ->values();
    }

    /**
     * Those whose goods travel with the line's parcel as themselves. Not those that went into
     * Banij's stock because the line did not go ahead ({@see KeepApprovedGoods}). Nor, once a
     * parcel was counted in, those of a line that still had all of Banij's own units set aside:
     * they are among Banij's units from then on, and what is sent again is taken from its own hold.
     *
     * @return Collection<int, SupplierFulfilmentCommitment>
     */
    public static function withParcel(OrderItem $item): Collection
    {
        $bought = self::bought($item)->reject(fn (SupplierFulfilmentCommitment $vendorOrder) => KeepApprovedGoods::wasKept($vendorOrder))->values();

        return $bought->isNotEmpty() && self::hasBanijHold($item) && self::receivedReturns($item)->exists() ? collect() : $bought;
    }

    /** How many of the line's units those are. */
    public static function unitsWithParcel(OrderItem $item): int
    {
        return min((int) $item->quantity, (int) self::withParcel($item)->sum(fn (SupplierFulfilmentCommitment $vendorOrder) => $vendorOrder->receipt->approved_quantity ?? 0));
    }

    /**
     * Whether nothing of the line is out with a parcel, its units having been put back on sale
     * by a cancellation. Goods bought from a vendor are looked at first: Banij's own hold on
     * the line may have been given back while they are still with the courier.
     */
    public static function nothingIsOut(OrderItem $item): bool
    {
        return self::unitsWithParcel($item) === 0 && OrderLineReservation::wasGivenBack($item);
    }

    /**
     * Whether a parcel already brought these goods into Banij's stock, so they must never be
     * counted in again when the line ends. Sent again since, they are out once more, unless
     * the line's own hold is what sent them.
     */
    public static function cameBack(SupplierFulfilmentCommitment $vendorOrder): bool
    {
        $item = $vendorOrder->orderItem;

        if ($item === null) {
            return false;
        }

        $lastSent = OrderRedelivery::query()->where('order_id', $item->order_id)->max('created_at');

        return self::receivedReturns($item)
            ->when($lastSent !== null && ! self::hasBanijHold($item), fn ($query) => $query
                ->whereHas('courierReturn', fn ($return) => $return->where('opened_at', '>=', $lastSent)))
            ->exists();
    }

    /**
     * Banij's own units were taken for the whole line, whether or not they were given back
     * since. No longer once a vendor's left in their place: those went back on sale for good,
     * and the vendor's are counted as themselves ({@see ReleaseUnitsVendorReplaced}).
     */
    public static function hasBanijHold(OrderItem $item): bool
    {
        $hold = OrderLineReservation::current($item);

        return $hold !== null && $hold->stock_item_id !== null && $hold->status === StockReservationStatus::Committed
            && GiveBackOrderStock::replacedUnits($hold) === 0;
    }

    /** Banij's own units taken for the line all still stand beside the vendor's that go out instead, and never leave the shelf. */
    public static function banijHoldStands(OrderItem $item): bool
    {
        $hold = OrderLineReservation::current($item);

        return $hold !== null && self::hasBanijHold($item) && ! GiveBackOrderStock::wasReturned($hold);
    }

    /** @return Builder<CourierReturnItem> */
    protected static function receivedReturns(OrderItem $item): Builder
    {
        return CourierReturnItem::query()
            ->where('order_item_id', $item->id)
            ->whereHas('courierReturn', fn ($return) => $return->where('status', CourierReturnStatus::Received->value));
    }
}
