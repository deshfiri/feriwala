<?php

namespace App\Http\Resources\Mobile\Supplier\PurchaseInvoices;

use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Http\Resources\Mobile\MoneyResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A purchase invoice Banij wrote for goods it paid the supplier for (D131, release 4).
 *
 * @mixin SupplierPurchaseInvoice
 */
class SupplierPurchaseInvoiceResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            /** Public identifier (ULID). */
            'id' => $this->public_id,
            /** PINV-<year>-<six digits>. */
            'number' => $this->number,
            'product_name' => $this->product_name,
            'variant_label' => $this->variant_label,
            'quantity' => $this->quantity,
            'unit_rate' => new MoneyResource($this->unit_rate),
            'total' => new MoneyResource($this->total),
            /** The wallet entry that paid it. */
            'settlement_reference' => $this->settlement_reference,
            'issued_at' => $this->issued_at->toIso8601String(),
            /** The PDF copy, for the signed-in supplier. */
            'pdf_url' => route('mobile.v1.supplier.purchase-invoices.pdf', $this->public_id),
        ];
    }
}
