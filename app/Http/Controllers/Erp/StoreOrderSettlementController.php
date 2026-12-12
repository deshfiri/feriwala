<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Billing\Documents\BillingDocument;
use App\Domain\Billing\Documents\BillingPdf;
use App\Domain\Billing\Documents\BillingPrintPage;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Queries\StorefrontProfitSummary;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as DownloadResponse;

/**
 * A delivered storefront order's settlement statement (D12, D34): what the
 * customer paid, what Banij kept for the product, delivery and the COD charge
 * or gateway fee, and the Partner's profit — on screen, as a PDF and to print,
 * like an invoice.
 *
 * Only the account's own storefront orders, and only once delivered: before
 * that there is nothing settled to state, and the order is a 404 here.
 */
class StoreOrderSettlementController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected StorefrontProfitSummary $profits,
        protected BillingDocument $document,
        protected BillingPdf $pdf,
        protected BillingPrintPage $print,
    ) {}

    public function show(Request $request, string $order): Response
    {
        [$record, $profit, $account] = $this->settled($request, $order);

        return Inertia::render('store-orders/settlement', [
            'order' => ['id' => $record->public_id, 'reference' => $record->reference],
            'document' => $this->document->settlement($profit, $record, $account),
            'urls' => [
                'back' => route('store-orders.show', $record->public_id),
                'pdf' => route('store-orders.settlement.pdf', $record->public_id),
                'print' => route('store-orders.settlement.print', ['order' => $record->public_id, 'autoprint' => 1]),
            ],
        ]);
    }

    public function download(Request $request, string $order): DownloadResponse
    {
        [$record, $profit, $account] = $this->settled($request, $order);

        return $this->pdf->download(fn () => $this->document->settlement($profit, $record, $account, embedLogo: true), 'settlement-'.$record->reference);
    }

    public function print(Request $request, string $order): DownloadResponse
    {
        [$record, $profit, $account] = $this->settled($request, $order);

        return $this->print->response(
            fn () => $this->document->settlement($profit, $record, $account, embedLogo: true),
            pageUrl: route('store-orders.settlement.print', $record->public_id),
            pdfUrl: route('store-orders.settlement.pdf', $record->public_id),
            size: $request->string('size')->toString(),
            autoprint: $request->boolean('autoprint'),
        );
    }

    /**
     * The account's own delivered storefront order and its profit record, or a 404.
     *
     * @return array{0: Order, 1: array<string, mixed>, 2: BusinessAccount}
     */
    protected function settled(Request $request, string $publicId): array
    {
        $account = $this->businessAccountFor($request);

        /** @var Order|null $order */
        $order = Order::query()
            ->with(['items', 'website'])
            ->where('public_id', $publicId)
            ->whereIn('source', [OrderSource::Website->value, OrderSource::Exchange->value])
            ->where('business_account_id', $account->id)
            ->first();

        abort_if($order === null, 404);

        $profit = $this->profits->forOrder($order);

        abort_if($profit === null || ($profit['delivered_at'] ?? null) === null, 404);

        return [$order, $profit, $account];
    }
}
