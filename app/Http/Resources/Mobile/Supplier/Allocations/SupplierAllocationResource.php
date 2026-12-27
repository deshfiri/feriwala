<?php

namespace App\Http\Resources\Mobile\Supplier\Allocations;

use App\Domain\Supplier\Data\SupplierAllocatedLine;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Http\Resources\Mobile\MoneyResource;
use App\Http\Resources\Mobile\Supplier\Payables\SupplierPlatformFeeResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One order line allocated to the Supplier (D25, P13-21), as the list shows it.
 *
 * Only what the Supplier may see: its own rate and the line's payable, never
 * the Platform Rate, the margin or the buyer. On a line split between sources,
 * the quantity, rate and payable are this Supplier's own share only.
 *
 * @property SupplierAllocatedLine $resource
 */
class SupplierAllocationResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;
        $item = $line->item;

        return [
            /** Public identifier of the order line (ULID). */
            'id' => $item->public_id,
            'order_reference' => $item->order->reference,
            'order_status' => $item->order->status->value,
            'placed_at' => $item->order->placed_at->toIso8601String(),
            'product_name' => $item->product_name,
            /** Public id of the variation, when there is one. */
            'variant' => $item->variant?->public_id,
            /** Units allocated to this supplier on the line. */
            'quantity' => $line->quantity,
            /** This supplier's rate; null when its allocations on the line differ in rate. */
            'supplier_rate' => MoneyResource::nullable($line->supplierRate),
            'allocated_at' => $line->allocatedAt?->toIso8601String(),
            /** This supplier's own payable for the line, or null. */
            'payable' => $this->payable(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function payable(): ?array
    {
        $payable = $this->resource->payable;

        if ($payable === null) {
            return null;
        }

        $breakdown = app(SupplierPayableBreakdowns::class)->of($payable);

        return [
            'id' => $payable->public_id,
            'reference' => $payable->reference,
            'status' => $payable->status->value,
            'status_label' => $payable->status->label(),
            'status_tone' => $payable->status->tone(),
            'gross_amount' => new MoneyResource($payable->gross_amount),
            /** What the supplier gets: `gross_amount` less every reversal and the Platform fee (D140). */
            'net_amount' => new MoneyResource($breakdown->net),
            /** Added in D140: the Platform fee on the goods, already off `net_amount`; null when there is none. */
            'platform_fee' => SupplierPlatformFeeResource::nullable($breakdown),
            'delivered_at' => $payable->delivered_at?->toIso8601String(),
            'payment_settled_at' => $payable->payment_settled_at?->toIso8601String(),
            'eligible_at' => $payable->eligible_at?->toIso8601String(),
        ];
    }
}
