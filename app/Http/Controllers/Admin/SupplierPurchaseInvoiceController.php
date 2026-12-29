<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Documents\BillingPrintPage;
use App\Domain\Supplier\Documents\SupplierPurchaseInvoiceDocument;
use App\Domain\Supplier\Models\SupplierPurchaseInvoice;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Supplier\PurchaseInvoiceController;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as DownloadResponse;

/**
 * Every vendor's purchase invoices, for staff who may see what Banij owes
 * vendors (`supplier_payable.view`) (D131, release 4).
 */
class SupplierPurchaseInvoiceController extends Controller
{
    public function __construct(
        protected SupplierPurchaseInvoiceDocument $document,
        protected BillingPdf $pdf,
        protected BillingPrintPage $print,
    ) {}

    public function index(Request $request): Response
    {
        $this->mayView($request);

        $invoices = SupplierPurchaseInvoice::query()
            ->with('supplier:id,business_name')
            ->when($request->filled('supplier'), fn ($q) => $q->whereHas('supplier', fn ($s) => $s->where('public_id', $request->string('supplier')->toString())))
            ->tap(fn ($query) => Search::in($query, $request->string('search')->toString(), [
                Search::code('supplier_purchase_invoices.number'),
                Search::text('supplier_purchase_invoices.product_name'),
                Search::text('supplier_purchase_invoices.variant_label'),
                Search::vendor('supplier_purchase_invoices.supplier_id'),
            ]))
            ->orderByDesc('issued_at')
            ->orderByDesc('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (SupplierPurchaseInvoice $invoice) => [
                ...PurchaseInvoiceController::row($invoice),
                'supplier' => $invoice->supplier->business_name,
            ]);

        return Inertia::render('admin/supplier-purchase-invoices/index', ['invoices' => $invoices]);
    }

    public function show(Request $request, string $invoice): Response
    {
        $this->mayView($request);
        $record = $this->find($invoice);

        return Inertia::render('admin/supplier-purchase-invoices/show', [
            'invoice' => [...PurchaseInvoiceController::row($record), 'supplier' => $record->supplier->business_name],
            'document' => $this->document->for($record, forStaff: true),
        ]);
    }

    public function download(Request $request, string $invoice): DownloadResponse
    {
        $this->mayView($request);
        $record = $this->find($invoice);

        return $this->pdf->download(fn () => $this->document->for($record, forStaff: true, embedLogo: true), $record->number);
    }

    public function print(Request $request, string $invoice): DownloadResponse
    {
        $this->mayView($request);
        $record = $this->find($invoice);

        return $this->print->response(
            fn () => $this->document->for($record, forStaff: true, embedLogo: true),
            pageUrl: route('admin.supplier-purchase-invoices.print', $record->public_id),
            pdfUrl: route('admin.supplier-purchase-invoices.pdf', $record->public_id),
            size: $request->string('size')->toString(),
            autoprint: $request->boolean('autoprint'),
        );
    }

    protected function find(string $invoice): SupplierPurchaseInvoice
    {
        return SupplierPurchaseInvoice::query()->where('public_id', $invoice)->firstOrFail();
    }

    protected function mayView(Request $request): void
    {
        /** @var User $user */
        $user = $request->user();

        abort_unless($user->can(PermissionCatalogue::name(PermissionModule::SupplierPayable, PermissionAction::View)), 403);
    }
}
