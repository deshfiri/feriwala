<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Data\PaymentReceipt;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Documents\BillingPrintPage;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\BillingFigures;
use App\Domain\Billing\Queries\DocumentFilters;
use App\Http\Controllers\Controller;
use App\Support\Search\Search;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as DownloadResponse;

/**
 * An account's own payment receipts (§26.4).
 *
 * **Self-scoped by construction** (§31.3). Receipts are reached through the
 * signed-in person's account relation, never by looking a payment up globally
 * and checking afterwards — so a changed identifier finds nothing rather than
 * finding somebody else's receipt and being refused. The difference matters:
 * one of those tells an attacker the payment exists.
 *
 * Only settled payments appear. There is no such thing as a receipt for money
 * that did not arrive, and the query says so rather than the page hiding it.
 */
class ReceiptController extends Controller
{
    use ResolvesBusinessAccount;

    /** How many receipts the list shows before paging. */
    public const PER_PAGE = 20;

    public function __construct(
        protected BillingDocument $document,
        protected BillingPdf $pdf,
        protected BillingPrintPage $print,
    ) {}

    public function index(Request $request): Response
    {
        $account = $this->businessAccountFor($request);

        $filters = DocumentFilters::from($request, ['refunded']);

        $documents = Payment::query()
            ->where('business_account_id', $account->id)
            // A receipt's number is its payment's reference with RCP- before it.
            ->when($filters['search'], fn ($query, string $term) => Search::in($query, $term, [Search::code("'RCP-' || payments.reference")]))
            ->when($filters['from'], fn ($query, string $day) => $query->whereDate('completed_at', '>=', $day))
            ->when($filters['to'], fn ($query, string $day) => $query->whereDate('completed_at', '<=', $day))

            // Money that actually arrived, which is the only thing a receipt
            // can be issued for.
            ->whereNotNull('completed_at');

        $refunded = fn () => (clone $documents)->whereIn('status', [PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded]);
        $counts = ['all' => (clone $documents)->count(), 'refunded' => $refunded()->count()];

        $payments = ($filters['status'] === 'refunded' ? $refunded() : clone $documents)
            ->with('allocations')
            ->orderByDesc('completed_at')
            // A stable tie-break: several payments can complete in the same
            // second, and without this their order changes between page loads.
            ->orderByDesc('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return Inertia::render('finance/receipts', [
            'receipts' => [
                'data' => $payments->getCollection()
                    ->map(fn (Payment $payment) => $this->summary($payment))
                    ->filter()
                    ->values()
                    ->all(),
                'current_page' => $payments->currentPage(),
                'last_page' => $payments->lastPage(),
                'per_page' => $payments->perPage(),
                'from' => $payments->firstItem(),
                'to' => $payments->lastItem(),
                'total' => $payments->total(),
            ],
            'filters' => $filters,
            // How many each tile would show under the other filters.
            'counts' => $counts,
            'figures' => app(BillingFigures::class)->forAccount($account),
        ]);
    }

    public function show(Request $request, string $payment): Response
    {
        $account = $this->businessAccountFor($request);
        [$record, $receipt] = $this->find($account, $payment);

        return Inertia::render('finance/receipt', [
            'receipt' => [...$receipt->toArray(), 'id' => $record->public_id],
            'document' => $this->document->receipt($receipt, $account),
        ]);
    }

    /**
     * The same receipt as a PDF file, to keep.
     */
    public function download(Request $request, string $payment): DownloadResponse
    {
        $account = $this->businessAccountFor($request);
        [$record, $receipt] = $this->find($account, $payment);

        return $this->pdf->download($this->inEnglish($record, $receipt, $account), $receipt->number);
    }

    /**
     * The same receipt as a page to print, as an order's invoice prints: the
     * print panel, the paper, and with `autoprint` the print dialog at once.
     */
    public function print(Request $request, string $payment): DownloadResponse
    {
        $account = $this->businessAccountFor($request);
        [$record, $receipt] = $this->find($account, $payment);

        return $this->print->response(
            $this->inEnglish($record, $receipt, $account),
            pageUrl: route('subscription.receipts.print', $record->public_id),
            pdfUrl: route('subscription.receipts.pdf', $record->public_id),
            size: $request->string('size')->toString(),
            autoprint: $request->boolean('autoprint'),
        );
    }

    /**
     * The receipt for the paper, built again when called — inside the English
     * locale the paper is drawn in — so labels such as the payment's purpose
     * come out in English too.
     *
     * @return Closure(): array<string, mixed>
     */
    protected function inEnglish(Payment $record, PaymentReceipt $receipt, BusinessAccount $account): Closure
    {
        return fn () => $this->document->receipt(PaymentReceipt::forPayment($record) ?? $receipt, $account, embedLogo: true);
    }

    /**
     * One of this account's payments with its receipt, or a 404: somebody
     * else's payment, or one that never settled, has no receipt to show.
     *
     * @return array{0: Payment, 1: PaymentReceipt}
     */
    protected function find(BusinessAccount $account, string $payment): array
    {
        $record = Payment::query()
            ->where('business_account_id', $account->id)
            ->where('public_id', $payment)
            ->with('allocations')
            ->firstOrFail();

        $receipt = PaymentReceipt::forPayment($record);

        abort_if($receipt === null, 404);

        return [$record, $receipt];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function summary(Payment $payment): ?array
    {
        $receipt = PaymentReceipt::forPayment($payment);

        if ($receipt === null) {
            return null;
        }

        return [
            'id' => $payment->public_id,
            'number' => $receipt->number,
            'purpose' => $receipt->purpose,
            'amount' => $receipt->amount,
            'paid_at' => $receipt->paidAt->toIso8601String(),
            'is_sandbox' => $receipt->isSandbox,
            'refunded_total' => $receipt->refundedTotal,
        ];
    }
}
