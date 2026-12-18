<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Insights;
use App\Domain\Reporting\Queries\VendorMetrics;
use App\Domain\Supplier\Models\Supplier;
use App\Domain\Supplier\Models\SupplierWallet;
use App\Domain\Supplier\Queries\SupplierDashboardSnapshot;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureSupplierIsOperational;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The Supplier portal's landing screen (D25, P13-1).
 *
 * Reachable regardless of application status — a Draft or Suspended Supplier
 * needs to see where their application stands. Operational actions (listing
 * submission, rates, stock) are their own routes, gated separately by
 * {@see EnsureSupplierIsOperational}; the figures below follow the same
 * boundary: a Supplier that is not yet operational is sent none of them, since
 * every underlying screen already refuses it.
 *
 * Every figure is scoped by this Supplier's own `supplier_id` and nothing
 * else, matching every other Supplier-guarded controller (self-scoping is a
 * query concern, §31.3) — the wallet balance is read straight off
 * {@see SupplierWallet::availableBalance()}, never recomputed here.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, SupplierDashboardSnapshot $snapshot, VendorMetrics $metrics): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        $page = [
            'status' => $supplier->status,
            'statusLabel' => $supplier->status->label(),
            'isOperational' => $supplier->isOperational(),
            'snapshot' => null,
        ];

        if (! $supplier->isOperational()) {
            return Inertia::render('supplier/dashboard', $page);
        }

        $filters = DashboardFilters::forPeriod($request);

        // Worked out once for the chart and the sentences about it.
        $overTime = null;
        $owed = null;
        $performance = function () use (&$overTime, $metrics, $supplier, $filters): array {
            return $overTime ??= $metrics->performance($supplier, $filters);
        };
        $payouts = function () use (&$owed, $metrics, $supplier, $filters): array {
            return $owed ??= $metrics->payouts($supplier, $filters);
        };

        return Inertia::render('supplier/dashboard', [
            ...$page,
            'snapshot' => $this->snapshot($snapshot, $supplier),
            'attention' => $metrics->attention($supplier),
            'filters' => $filters->toArray(),
            'today' => Inertia::defer(fn () => $this->safely(fn () => $metrics->today($supplier, $filters)), 'today'),
            'performance' => Inertia::defer(fn () => $this->safely($performance), 'performance'),
            'payouts' => Inertia::defer(fn () => $this->safely($payouts), 'performance'),
            'insights' => Inertia::defer(fn () => $this->safely(fn () => [
                'items' => (new Insights)->sales($performance())->payouts($payouts())->toArray(),
            ]), 'performance'),
            'lists' => Inertia::defer(fn () => $this->safely(fn () => [
                'best_sellers' => $metrics->bestSellers($supplier, $filters),
                'recent_orders' => $metrics->recent($supplier),
            ]), 'lists'),
        ]);
    }

    /**
     * The mobile app's own figures, with the money written out for the page.
     *
     * @return array<string, mixed>
     */
    protected function snapshot(SupplierDashboardSnapshot $snapshot, Supplier $supplier): array
    {
        $figures = $snapshot->for($supplier);
        $written = fn (array $amounts): array => array_map(fn (Money $amount) => $amount->jsonSerialize(), $amounts);

        return [
            ...$figures,
            'payables' => $written($figures['payables']),
            'wallet' => $figures['wallet'] === null ? null : $written($figures['wallet']),
        ];
    }

    /**
     * Run one widget; if it fails, report it and send an error state instead.
     *
     * @param  callable(): array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    protected function safely(callable $widget): array
    {
        try {
            return $widget();
        } catch (Throwable $exception) {
            report($exception);

            return ['error' => true];
        }
    }
}
