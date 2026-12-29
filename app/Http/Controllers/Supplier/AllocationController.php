<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Supplier\Data\SupplierAllocatedLine;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Queries\SupplierAllocatedLines;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A Supplier's own allocated order lines (D25, P13-21).
 *
 * Read through {@see SupplierAllocatedLines}, the same query as the mobile API:
 * lines allocated at checkout and lines staff allocated to this Supplier, each
 * showing only this Supplier's own share — one Supplier can never see
 * another's allocation, another's rate, or an order line that is not its own. Only what §-equivalent D25 lets a Supplier see:
 * the product and variation, the quantity, its own Supplier Rate, and the
 * line's pending or eligible payable — never the Client's identity beyond
 * what fulfilment needs, never the Platform Rate or margin.
 */
class AllocationController extends Controller
{
    public function __construct(
        protected SupplierAllocatedLines $lines,
        protected SupplierPayableBreakdowns $breakdowns,
    ) {}

    public function index(Request $request): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $lines = $this->lines->paginate($supplier, $request->string('search')->toString());
        $this->breakdowns->prepare(array_map(fn (SupplierAllocatedLine $line) => $line->payable, $lines->items()));

        return Inertia::render('supplier/allocations/index', [
            'allocations' => $lines->through(fn (SupplierAllocatedLine $line) => $this->row($line)),
        ]);
    }

    public function show(Request $request, string $item): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return Inertia::render('supplier/allocations/show', [
            'allocation' => $this->row($this->lines->find($supplier, $item), detailed: true),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(SupplierAllocatedLine $line, bool $detailed = false): array
    {
        $item = $line->item;
        $payable = $line->payable;

        return [
            'id' => $item->public_id,
            'order_reference' => $item->order->reference,
            'order_status' => $item->order->status->value,
            'placed_at' => $item->order->placed_at->toIso8601String(),
            'product_name' => $item->product_name,
            'variant' => $item->variant?->public_id,
            'quantity' => $line->quantity,
            'supplier_rate' => $line->supplierRate?->jsonSerialize(),
            'allocated_at' => $line->allocatedAt?->toIso8601String(),
            'payable' => $payable === null ? null : [
                'id' => $payable->public_id,
                'reference' => $payable->reference,
                'status' => $payable->status->value,
                'status_label' => $payable->status->label(),
                'status_tone' => $payable->status->tone(),
                'gross_amount' => $payable->gross_amount->jsonSerialize(),
                // What this Supplier gets: after what was taken off and the Platform fee (D140).
                'net_amount' => $this->breakdowns->of($payable)->net->jsonSerialize(),
                'paid_on_approval' => $payable->isPaidOnApproval(),
                'quantity' => $payable->quantity,
                'approved_quantity' => $detailed ? $payable->approvedQuantity() : null,
                'delivered_at' => $payable->delivered_at?->toIso8601String(),
                'payment_settled_at' => $payable->payment_settled_at?->toIso8601String(),
                'eligible_at' => $payable->eligible_at?->toIso8601String(),
                'reversals' => $detailed ? $payable->reversals->map(fn ($reversal) => [
                    'quantity' => $reversal->quantity,
                    'amount' => $reversal->amount->jsonSerialize(),
                    'reason' => $reversal->reason,
                    'created_at' => $reversal->created_at->toIso8601String(),
                ])->all() : null,
            ],
        ];
    }
}
