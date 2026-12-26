<?php

namespace App\Http\Controllers\Api\Mobile\V1\Supplier\PurchaseInvoices;

use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Supplier\Documents\SupplierPurchaseInvoiceDocument;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Supplier\ResolvesSupplier;
use App\Http\Resources\Mobile\Supplier\PurchaseInvoices\SupplierPurchaseInvoiceResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Symfony\Component\HttpFoundation\Response;

/**
 * The supplier's purchase invoices: one for every payment Banij made it for
 * goods (D131, release 4). Read-only, scoped by `supplier_id`, so another
 * supplier's invoice is a `404`.
 */
class PurchaseInvoiceController extends MobileController
{
    use ResolvesSupplier;

    /**
     * Purchase invoices
     *
     * Newest first, 20 to a page.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $invoices = SupplierPurchaseInvoice::query()
            ->where('supplier_id', $this->supplierFor($request)->id)
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString();

        return SupplierPurchaseInvoiceResource::collection($invoices);
    }

    /**
     * Purchase invoice detail
     */
    public function show(Request $request, string $invoice): SupplierPurchaseInvoiceResource
    {
        return new SupplierPurchaseInvoiceResource($this->find($request, $invoice));
    }

    /**
     * Purchase invoice PDF
     *
     * The invoice as a PDF file, the same one the panel downloads.
     */
    public function download(Request $request, string $invoice, SupplierPurchaseInvoiceDocument $document, BillingPdf $pdf): Response
    {
        $record = $this->find($request, $invoice);

        return $pdf->download(fn () => $document->for($record, embedLogo: true), $record->number);
    }

    protected function find(Request $request, string $invoice): SupplierPurchaseInvoice
    {
        return SupplierPurchaseInvoice::query()
            ->where('supplier_id', $this->supplierFor($request)->id)
            ->where('public_id', $invoice)
            ->firstOrFail();
    }
}
