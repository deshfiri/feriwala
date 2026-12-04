<?php

namespace App\Domain\Order\Queries;

use App\Domain\Courier\Models\Shipment;
use App\Domain\Order\Models\Order;
use Illuminate\Support\Collection;

/**
 * The order a scanned barcode belongs to.
 *
 * What a scanner reads off the paperwork: the order reference (the invoice's
 * barcode), the shop's own order number, or the parcel's tracking number,
 * consignment or shipment reference (the shipping label's barcode). Matched
 * exactly — a scan is never a search.
 */
class FindOrderByScan
{
    public const MAX_LENGTH = 64;

    /**
     * @return Collection<int, Order> none, one, or several when the code is ambiguous
     */
    public function find(string $code): Collection
    {
        $code = trim($code);

        if ($code === '' || mb_strlen($code) > self::MAX_LENGTH) {
            return new Collection;
        }

        $byOrder = Order::query()
            ->where('reference', strtoupper($code))
            ->orWhere('storefront_order_reference', $code)
            ->limit(5)
            ->get();

        if ($byOrder->isNotEmpty()) {
            return $byOrder->values();
        }

        $orderIds = Shipment::query()
            ->where('tracking_number', $code)
            ->orWhere('external_id', $code)
            ->orWhere('reference', strtoupper($code))
            ->limit(5)
            ->pluck('order_id')
            ->unique();

        return Order::query()->whereIn('id', $orderIds)->get()->values();
    }
}
