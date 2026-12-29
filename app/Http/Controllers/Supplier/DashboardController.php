<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Learning\LearningViewer;
use App\Domain\Learning\Queries\LearningLibrary;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\VendorSales;
use App\Domain\Supplier\Enums\FulfilmentCommitmentStatus;
use App\Domain\Supplier\Enums\ListingStatus;
use App\Domain\Supplier\Enums\OfferStatus;
use App\Domain\Supplier\Enums\SupplierWithdrawalStatus;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierFulfilmentCommitment;
use App\Domain\Supplier\Models\SupplierLedgerEntry;
use App\Domain\Supplier\Models\SupplierOffer;
use App\Domain\Supplier\Models\SupplierOfferStock;
use App\Domain\Supplier\Models\SupplierProductListing;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\Models\SupplierWithdrawal;
use App\Domain\Supplier\Queries\SupplierEarnings;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSupplierIsOperational;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Supplier portal's landing screen (D25, P13-1).
 *
 * Reachable whatever the application's status — a Draft Supplier needs to see
 * where their application stands; a suspended or closed one has its own screen
 * (D147, D148). Operational actions (listing submission, rates, stock) are their own routes, gated separately by
 * {@see EnsureSupplierIsOperational}; the snapshot cards below follow the same
 * boundary; a Supplier that is not yet operational sees none of them, since
 * every underlying screen already refuses it.
 *
 * Every figure is scoped by this Supplier's own `supplier_id` and nothing
 * else, matching every other Supplier-guarded controller (self-scoping is a
 * query concern, §31.3) — the wallet balance is read straight off
 * {@see SupplierWallet::availableBalance()}, never recomputed here.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, VendorSales $sales, LearningLibrary $learning): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $page = [
            'greeting' => $this->greeting($supplier),
            'status' => $supplier->status,
            'statusLabel' => $supplier->status->label(),
            'isOperational' => $supplier->isOperational(),
            'snapshot' => $supplier->isOperational() ? $this->snapshot($supplier) : null,
        ];

        if ($supplier->isOperational()) {
            // Their own sales over a period they choose; nothing else in the
            // address is read, so there is no partner or website to name.
            $filters = DashboardFilters::fromRequest($request->duplicate($request->only(['period', 'from', 'to'])));

            $page['filters'] = $filters->toArray();
            $page['sales'] = Inertia::defer(fn () => $this->safely(fn () => $sales->kpis($supplier, $filters)), 'sales');
            // Laid out as the Partner dashboard is (owner, 2026-12-26): the
            // period's trend and where the orders stand, then the activity.
            $page['charts'] = Inertia::defer(fn () => $this->safely(fn () => [
                'trend' => $sales->trend($supplier, $filters),
                'orders' => $this->orderBreakdown($supplier, $filters),
            ]), 'charts');
            $page['lists'] = Inertia::defer(fn () => $this->safely(fn () => [
                'best_sellers' => $sales->bestSellers($supplier, $filters),
                'recent_orders' => $this->recentOrders($supplier),
                'transactions' => $this->recentTransactions($supplier),
            ]), 'lists');
            // The newest videos for vendors, at the foot as on the Partner dashboard (D112).
            $page['learning'] = Inertia::defer(fn () => $this->safely(fn () => [
                'videos' => $learning->dashboard(LearningViewer::vendor($supplier)),
                'url' => route('supplier.learning.index'),
            ]), 'learning');
        }

        return Inertia::render('supplier/dashboard', $page);
    }

    /**
     * The greeting at the top, as the Partner and Admin dashboards greet: the
     * contact person's first name and the time of day in Dhaka.
     *
     * @return array{name: string, period: string}
     */
    protected function greeting(Supplier $supplier): array
    {
        $hour = (int) now()->format('G');

        return [
            'name' => explode(' ', trim((string) $supplier->contact_person_name))[0],
            'period' => match (true) {
                $hour < 12 => 'morning',
                $hour < 17 => 'afternoon',
                default => 'evening',
            },
        ];
    }

    /**
     * One part of the page; if it fails, report it and send an error state
     * instead, so the rest is unaffected.
     *
     * @param  callable(): array<string, mixed>  $part
     * @return array<string, mixed>
     */
    protected function safely(callable $part): array
    {
        try {
            return $part();
        } catch (Throwable $exception) {
            report($exception);

            return ['error' => true];
        }
    }

    /**
     * @return array{active_listings: int, pending_listings: int, active_offers: int, stock_available: int, withdrawals_pending: int, payables: array<string, mixed>, wallet: array<string, mixed>|null, orders: array{new: int, in_progress: int, ready: int, awaiting_check: int}}
     */
    protected function snapshot(Supplier $supplier): array
    {
        $wallet = SupplierWallet::query()->where('supplier_id', $supplier->id)->first();
        $currency = Currency::BDT;

        return [
            'active_listings' => SupplierProductListing::query()
                ->where('supplier_id', $supplier->id)
                ->whereIn('status', [ListingStatus::Approved->value, ListingStatus::PartiallyApproved->value])
                ->count(),

            // Not yet decided either way — a correction request is still an
            // open round, not a closed one.
            'pending_listings' => SupplierProductListing::query()
                ->where('supplier_id', $supplier->id)
                ->whereIn('status', [
                    ListingStatus::Submitted->value,
                    ListingStatus::UnderReview->value,
                    ListingStatus::CorrectionRequired->value,
                ])
                ->count(),

            'active_offers' => SupplierOffer::query()
                ->where('supplier_id', $supplier->id)
                ->where('status', OfferStatus::Active->value)
                ->count(),

            'stock_available' => (int) SupplierOfferStock::query()
                ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
                ->sum('quantity'),

            'withdrawals_pending' => SupplierWithdrawal::query()
                ->where('supplier_id', $supplier->id)
                ->whereIn('status', [SupplierWithdrawalStatus::Requested->value, SupplierWithdrawalStatus::UnderReview->value])
                ->count(),

            'payables' => $this->payableTotals($supplier, $currency),

            'wallet' => $wallet?->toBalances(),

            'orders' => $this->orderCounts($supplier),
        ];
    }

    /**
     * Where this vendor's orders stand (D131): new to accept, being worked on,
     * ready for Banij to collect, and waiting for Banij to check them.
     *
     * @return array{new: int, in_progress: int, ready: int, awaiting_check: int}
     */
    protected function orderCounts(Supplier $supplier): array
    {
        $counts = SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sum = fn (FulfilmentCommitmentStatus ...$statuses) => (int) collect($statuses)->sum(fn (FulfilmentCommitmentStatus $status) => (int) ($counts[$status->value] ?? 0));

        return [
            'new' => $sum(FulfilmentCommitmentStatus::AwaitingConfirmation),
            'in_progress' => $sum(FulfilmentCommitmentStatus::Confirmed, FulfilmentCommitmentStatus::Preparing),
            'ready' => $sum(FulfilmentCommitmentStatus::Ready),
            'awaiting_check' => $sum(FulfilmentCommitmentStatus::HandedOver, FulfilmentCommitmentStatus::UnderVerification),
        ];
    }

    /**
     * The period's vendor orders by where they stand, for the breakdown chart.
     *
     * @return array{total: int, slices: list<array{key: string, label: string, value: int, formatted: string, tone: int}>}
     */
    protected function orderBreakdown(Supplier $supplier, DashboardFilters $filters): array
    {
        $counts = SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->when($filters->start !== null, fn ($query) => $query->where('created_at', '>=', $filters->start))
            ->where('created_at', '<=', $filters->end)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sum = fn (FulfilmentCommitmentStatus ...$statuses) => (int) collect($statuses)->sum(fn (FulfilmentCommitmentStatus $status) => (int) ($counts[$status->value] ?? 0));

        $slices = [
            ['new', $sum(FulfilmentCommitmentStatus::AwaitingConfirmation), 1],
            ['in_progress', $sum(FulfilmentCommitmentStatus::Confirmed, FulfilmentCommitmentStatus::Preparing, FulfilmentCommitmentStatus::Ready), 2],
            ['awaiting_check', $sum(FulfilmentCommitmentStatus::HandedOver, FulfilmentCommitmentStatus::UnderVerification), 3],
            ['completed', $sum(FulfilmentCommitmentStatus::Approved, FulfilmentCommitmentStatus::Completed), 4],
            ['not_supplied', $sum(FulfilmentCommitmentStatus::Rejected, FulfilmentCommitmentStatus::Cancelled, FulfilmentCommitmentStatus::Failed), 5],
        ];

        return [
            'total' => array_sum(array_column($slices, 1)),
            'slices' => array_map(fn (array $slice) => [
                'key' => $slice[0],
                'label' => __('supplier.dashboard.charts.stages.'.$slice[0]),
                'value' => $slice[1],
                'formatted' => number_format($slice[1]),
                'tone' => $slice[2],
            ], $slices),
        ];
    }

    /**
     * The newest vendor orders, with where each stands.
     *
     * @return list<array<string, mixed>>
     */
    protected function recentOrders(Supplier $supplier): array
    {
        return array_values(SupplierFulfilmentCommitment::query()
            ->whereHas('offer', fn ($query) => $query->where('supplier_id', $supplier->id))
            ->with(['offer.product', 'offer.variant.values', 'orderItem.order', 'allocation', 'stockOrderPayable'])
            ->latest('id')
            ->limit(5)
            ->get()
            ->map(fn (SupplierFulfilmentCommitment $commitment) => [
                'id' => $commitment->public_id,
                'reference' => $commitment->reference,
                'product' => $commitment->suppliedItem()['product_name'],
                'quantity' => $commitment->quantity,
                'status_label' => $commitment->status->label(),
                'status_tone' => $commitment->status->tone(),
            ])
            ->all());
    }

    /**
     * The newest movements in the vendor's wallet: settlements, withdrawals, claims.
     *
     * @return list<array<string, mixed>>
     */
    protected function recentTransactions(Supplier $supplier): array
    {
        $wallet = SupplierWallet::query()->where('supplier_id', $supplier->id)->first();

        if ($wallet === null) {
            return [];
        }

        return array_values($wallet->ledgerEntries()->limit(5)->get()
            ->map(fn (SupplierLedgerEntry $entry) => [
                'id' => $entry->public_id,
                'reference' => $entry->reference,
                'type_label' => $entry->type->label(),
                'description' => $entry->description,
                'is_credit' => $entry->isCredit(),
                'amount' => $entry->amount()->jsonSerialize(),
                'created_at' => $entry->created_at->toIso8601String(),
            ])
            ->all());
    }

    /**
     * The vendor's money figures, from the one place they are worked out (D131).
     *
     * @return array<string, mixed>
     */
    protected function payableTotals(Supplier $supplier, Currency $currency): array
    {
        return array_map(fn (Money $amount) => $amount->jsonSerialize(), SupplierEarnings::for($supplier, $currency));
    }
}
