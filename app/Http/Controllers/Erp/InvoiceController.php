<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Documents\BillingPrintPage;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Invoice;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\BillingFigures;
use App\Domain\Billing\Queries\DocumentFilters;
use App\Domain\Billing\Queries\InvoicePayload;
use App\Http\Controllers\Controller;
use App\Support\Search\Search;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as DownloadResponse;

/**
 * An account's own invoices and payment history (§8.2).
 *
 * Self-scoped by construction: invoices are reached through the signed-in
 * person's account relation, never by looking an id up globally and checking
 * afterwards — so a changed identifier finds nothing rather than finding
 * somebody else's bill and being refused (§31.3).
 *
 * The shape is {@see InvoicePayload}'s, shared with the mobile API.
 */
class InvoiceController extends Controller
{
    use ResolvesBusinessAccount;

    /** How many invoices the list shows before paging. */
    public const PER_PAGE = 20;

    public function __construct(
        protected InvoicePayload $payload,
        protected BillingDocument $document,
        protected BillingPdf $pdf,
        protected BillingPrintPage $print,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);

        $filters = DocumentFilters::from($request, ['paid', 'unpaid']);
        $settled = [PaymentStatus::Paid, PaymentStatus::PartiallyRefunded];

        $documents = Invoice::query()
            ->where('business_account_id', $account->id)
            ->when($filters['search'], fn ($query, string $term) => Search::in($query, $term, [
                Search::code('invoices.number'),
                // The payment that settled it, by its reference.
                Search::custom(word: fn ($any, string $word) => $any->orWhereIn('invoices.payment_id', Payment::query()->select('payments.id')
                    ->tap(fn ($payments) => Search::in($payments, $word, [Search::code('payments.reference')])))),
            ]))
            ->when($filters['from'], fn ($query, string $day) => $query->whereDate('issued_at', '>=', $day))
            ->when($filters['to'], fn ($query, string $day) => $query->whereDate('issued_at', '<=', $day));

        // Paid is the payment's word, as the list's own pill reads it.
        $paid = fn () => (clone $documents)->whereHas('payment', fn ($payment) => $payment->whereIn('status', $settled));
        $unpaid = fn () => (clone $documents)->whereDoesntHave('payment', fn ($payment) => $payment->whereIn('status', $settled));
        $counts = ['all' => (clone $documents)->count(), 'paid' => $paid()->count(), 'unpaid' => $unpaid()->count()];

        $invoices = (match ($filters['status']) {
            'paid' => $paid(),
            'unpaid' => $unpaid(),
            default => clone $documents,
        })
            ->with('payment')
            ->orderByDesc('issued_at')
            // A stable tie-break: several invoices can be issued in the same
            // second, and without this their order changes between page loads.
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('finance/invoices', [
            'invoices' => [
                'data' => $invoices->getCollection()
                    ->map(fn (Invoice $invoice) => $this->payload->summary($invoice))
                    ->all(),
                'current_page' => $invoices->currentPage(),
                'last_page' => $invoices->lastPage(),
                'per_page' => $invoices->perPage(),
                'from' => $invoices->firstItem(),
                'to' => $invoices->lastItem(),
                'total' => $invoices->total(),
            ],
            'filters' => $filters,
            // How many each tile would show under the other filters.
            'counts' => $counts,
            'figures' => app(BillingFigures::class)->forAccount($account),
        ]);
    }

    public function show(Request $request, string $invoice): Response
    {
        $account = $this->businessAccountFor($request);
        $detail = $this->payload->detail($this->find($account, $invoice), $account);

        return Inertia::render('finance/invoice', [
            'invoice' => $detail,
            'document' => $this->document->invoice($detail, $account),
        ]);
    }

    /**
     * The same invoice as a PDF file, to keep.
     */
    public function download(Request $request, string $invoice): DownloadResponse
    {
        $account = $this->businessAccountFor($request);
        $record = $this->find($account, $invoice);

        return $this->pdf->download(fn () => $this->document->invoice($this->payload->detail($record, $account), $account, embedLogo: true), $record->number);
    }

    /**
     * The same invoice as a page to print, as an order's invoice prints: the
     * print panel, the paper, and with `autoprint` the print dialog at once.
     */
    public function print(Request $request, string $invoice): DownloadResponse
    {
        $account = $this->businessAccountFor($request);
        $record = $this->find($account, $invoice);

        return $this->print->response(
            fn () => $this->document->invoice($this->payload->detail($record, $account), $account, embedLogo: true),
            pageUrl: route('subscription.invoices.print', $record->public_id),
            pdfUrl: route('subscription.invoices.pdf', $record->public_id),
            size: $request->string('size')->toString(),
            autoprint: $request->boolean('autoprint'),
        );
    }

    /**
     * One of this account's invoices, or a 404 — never somebody else's.
     */
    protected function find(BusinessAccount $account, string $invoice): Invoice
    {
        return Invoice::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $invoice)
            ->with(['lines', 'payment.taxLines', 'payment.payable'])
            ->firstOrFail();
    }
}
