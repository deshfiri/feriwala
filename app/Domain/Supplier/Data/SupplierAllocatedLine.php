<?php

namespace App\Domain\Supplier\Data;

use App\Domain\Order\Models\OrderItem;
use App\Domain\Supplier\Models\SupplierPayable;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;

/**
 * One order line as one Supplier sees it (D25, P13-21).
 *
 * Every figure is this Supplier's own share of the line, never the line as a
 * whole: on a line split between sources, the quantity, rate and payable are
 * only those of this Supplier's own allocations, so another Supplier's share
 * never reaches it.
 */
final class SupplierAllocatedLine
{
    public function __construct(
        public readonly OrderItem $item,
        public readonly ?int $quantity,
        /** Null when this Supplier's allocations on the line carry different rates. */
        public readonly ?Money $supplierRate,
        public readonly ?CarbonImmutable $allocatedAt,
        public readonly ?SupplierPayable $payable,
    ) {}
}
