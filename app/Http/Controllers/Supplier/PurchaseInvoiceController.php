<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Documents\BillingPrintPage;
use App\Domain\Supplier\Documents\SupplierPurchaseInvoiceDocument;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Http\Controllers\Controller;
use App\Support\Search\Search;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as DownloadResponse;

/**
 * A vendor's own purchase invoices (D131, release 4): one for every payment
 * Banij made it for goods, to read, print and keep as a PDF.
 *
 * Scoped through the signed-in vendor's own `supplier_id`: another vendor's
 * invoice is a 404, never a refusal that admits it exists.
 */
class PurchaseInvoiceController extends Controller
{
    public function __construct(
        protected SupplierPurchaseInvoiceDocument $document,
        protected BillingPdf $pdf,
        protected BillingPrintPage $print,
    ) {}

    public function index(Request $request): Response
    {
        $invoices = SupplierPurchaseInvoice::query()
            ->where('supplier_id', $this->supplier($request)->id)
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_purchase_invoices.number'),
                Search::text('supplier_purchase_invoices.product_name'),
                Search::text('supplier_purchase_invoices.variant_label'),
            ]))
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(20)
            ->withQueryString()
            ->through(fn (SupplierPurchaseInvoice $invoice) => self::row($invoice));

        return Inertia::render('supplier/purchase-invoices/index', ['invoices' => $invoices]);
    }

    public function show(Request $request, string $invoice): Response
    {
        $record = $this->find($request, $invoice);

        return Inertia::render('supplier/purchase-invoices/show', [
            'invoice' => self::row($record),
            'document' => $this->document->for($record),
        ]);
    }

    public function download(Request $request, string $invoice): DownloadResponse
    {
        $record = $this->find($request, $invoice);

        return $this->pdf->download(fn () => $this->document->for($record, embedLogo: true), $record->number);
    }

    public function print(Request $request, string $invoice): DownloadResponse
    {
        $record = $this->find($request, $invoice);

        return $this->print->response(
            fn () => $this->document->for($record, embedLogo: true),
            pageUrl: route('supplier.purchase-invoices.print', $record->public_id),
            pdfUrl: route('supplier.purchase-invoices.pdf', $record->public_id),
            size: $request->string('size')->toString(),
            autoprint: $request->boolean('autoprint'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function row(SupplierPurchaseInvoice $invoice): array
    {
        return [
            'id' => $invoice->public_id,
            'number' => $invoice->number,
            'product_name' => $invoice->product_name,
            'variant_label' => $invoice->variant_label,
            'quantity' => $invoice->quantity,
            'unit_rate' => $invoice->unit_rate->jsonSerialize(),
            'total' => $invoice->total->jsonSerialize(),
            'issued_at' => $invoice->issued_at->toIso8601String(),
        ];
    }

    protected function find(Request $request, string $invoice): SupplierPurchaseInvoice
    {
        return SupplierPurchaseInvoice::query()
            ->where('supplier_id', $this->supplier($request)->id)
            ->where('public_id', $invoice)
            ->firstOrFail();
    }

    protected function supplier(Request $request): Supplier
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return $supplier;
    }
}
