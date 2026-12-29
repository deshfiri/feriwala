<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Reporting\Data\DashboardFilters;
use App\Domain\Reporting\Queries\CouponReport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Coupon reports (D124): what package and wholesale coupons did over a
 * period, and a CSV of each coupon's performance. Whoever may see coupons
 * sees the report; exporting needs `report.export`, and wholesale profit
 * needs `report.view_sensitive_data`, because it is worked out from costs.
 */
class CouponReportController extends Controller
{
    public function __construct(protected CouponReport $report) {}

    public function show(Request $request): Response
    {
        Gate::authorize('viewAny', Coupon::class);

        [$module, $period] = $this->filters($request);
        $actor = $this->actor($request);

        return Inertia::render('admin/coupons/reports', [
            'module' => $module->value,
            'modules' => $this->modules(),
            // The dashboards' period, for the same period button (owner, 2026-12-25).
            'filters' => $period->toArray(),
            'report' => $this->serialise($this->report->handle($module, $period->start, $period->end, $this->mayViewProfit($actor))),
            'can' => [
                'export' => $actor->can(PermissionCatalogue::name(PermissionModule::Report, PermissionAction::Export)),
                'profit' => $this->mayViewProfit($actor),
            ],
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        Gate::authorize('viewAny', Coupon::class);

        $actor = $this->actor($request);
        abort_unless($actor->can(PermissionCatalogue::name(PermissionModule::Report, PermissionAction::Export)), 403);

        [$module, $period] = $this->filters($request);
        $from = $period->start;
        $to = $period->end;
        $report = $this->report->handle($module, $from, $to, false);
        $filename = 'coupons-'.$module->value.'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($report, $module, $from, $to) {
            $handle = fopen('php://output', 'wb');

            if ($handle === false) {
                return;
            }

            // A byte-order mark, so a spreadsheet opens Bangla names as Bangla (D6).
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, ['Module', 'From', 'To']);
            fputcsv($handle, [$module->value, $from?->toDateString() ?? '', $to->toDateString()]);
            fputcsv($handle, []);
            fputcsv($handle, ['Code', 'Name', 'Uses', 'Given back', 'Discount given', 'Held now', 'Budget', 'Currency']);

            foreach ($report['coupons'] as $row) {
                fputcsv($handle, [
                    $this->cell($row['code']), $this->cell($row['name']), $row['uses'], $row['returned'],
                    $row['discount']->toDecimal(), $row['held']->toDecimal(),
                    $row['budget']?->toDecimal() ?? '', $row['discount']->currency->value,
                ]);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache',
        ]);
    }

    /**
     * The module and the period, read as the dashboards read theirs: a quick
     * period, or `custom` with its first and last day. An address with only
     * days (an older link) is taken as a range of its own; with neither, all
     * time.
     *
     * @return array{0: CouponModule, 1: DashboardFilters}
     */
    protected function filters(Request $request): array
    {
        $module = CouponModule::tryFrom($request->string('module')->toString()) ?? CouponModule::Package;

        if ($module === CouponModule::Wholesale && ! config('payment.platform_coupons')) {
            $module = CouponModule::Package;
        }

        $query = $request->query();

        if (! $request->filled('period') && ($request->filled('from') || $request->filled('to'))) {
            $query['period'] = 'custom';
        }

        // Only the period: a partner or a website is no filter here.
        unset($query['partner'], $query['website']);

        return [$module, DashboardFilters::fromRequest($request->duplicate($query))];
    }

    /**
     * Money as the page renders it; every other figure as it is.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    protected function serialise(array $report): array
    {
        array_walk_recursive($report, function (mixed &$value): void {
            if ($value instanceof Money) {
                $value = $value->jsonSerialize();
            }
        });

        return $report;
    }

    /** A cell a spreadsheet would run as a formula is written as plain text. */
    protected function cell(string $value): string
    {
        return preg_match('/^[=+\-@\t\r]/', $value) === 1 ? "'".$value : $value;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function modules(): array
    {
        $modules = config('payment.platform_coupons') ? CouponModule::cases() : [CouponModule::Package];

        return array_map(fn (CouponModule $one) => ['value' => $one->value, 'label' => (string) __('billing.package_coupons.module.'.$one->value)], $modules);
    }

    protected function mayViewProfit(User $actor): bool
    {
        return ! $actor->hasAccountMembership()
            && $actor->can(PermissionCatalogue::name(PermissionModule::Report, PermissionAction::ViewSensitiveData));
    }

    protected function actor(Request $request): User
    {
        $actor = $request->user();

        abort_unless($actor instanceof User, 403);

        return $actor;
    }
}
