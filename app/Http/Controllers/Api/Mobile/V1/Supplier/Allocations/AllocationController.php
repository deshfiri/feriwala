<?php

namespace App\Http\Controllers\Api\Mobile\V1\Supplier\Allocations;

use App\Domain\Supplier\Data\SupplierAllocatedLine;
use App\Domain\Supplier\Queries\SupplierAllocatedLines;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\ResolvesSupplier;
use App\Http\Resources\Mobile\Supplier\Allocations\SupplierAllocationDetailResource;
use App\Http\Resources\Mobile\Supplier\Allocations\SupplierAllocationResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * A Supplier's own allocated order lines (D25, P13-21). Read-only.
 *
 * Read through {@see SupplierAllocatedLines}, the same query as the web: lines
 * allocated at checkout and lines staff allocated to this Supplier, each showing
 * only this Supplier's own share. Another Supplier's order line is a `404`. Closed to a supplier that is not operational
 * (`403 supplier_not_operational`).
 */
class AllocationController extends MobileController
{
    use ResolvesSupplier;

    public function __construct(
        protected SupplierAllocatedLines $lines,
        protected SupplierPayableBreakdowns $breakdowns,
    ) {}

    /**
     * Allocations
     *
     * The order lines allocated to the supplier, newest first, 20 to a page,
     * each with its own rate and its payable. Never the platform rate or margin.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $lines = $this->lines->paginate($this->supplierFor($request));
        $this->breakdowns->prepare(array_map(fn (SupplierAllocatedLine $line) => $line->payable, $lines->items()));

        return SupplierAllocationResource::collection($lines);
    }

    /**
     * Allocation detail
     *
     * One allocated order line with the reversals on its payable. `404` for a
     * line that is not this supplier's.
     */
    public function show(Request $request, string $item): SupplierAllocationDetailResource
    {
        return new SupplierAllocationDetailResource(
            $this->lines->find($this->supplierFor($request), $item),
        );
    }
}
