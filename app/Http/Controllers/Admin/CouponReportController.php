<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Billing\Enums\CouponModule;
use App\Domain\Billing\Models\Coupon;
use App\Domain\Reporting\Queries\CouponReport;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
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

        [$module, $from, $to] = $this->filters($request);
        $actor = $this->actor($request);

        return Inertia::render('admin/coupons/reports', [
            'module' => $module->value,
            'modules' => $this->modules(),
            'filters' => ['from' => $from?->toDateString(), 'to' => $to?->toDateString()],
            'report' => $this->serialise($this->report->handle($module, $from, $to, $this->mayViewProfit($actor))),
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

        [$module, $from, $to] = $this->filters($request);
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
            fputcsv($handle, [$module->value, $from?->toDateString() ?? '', $to?->toDateString() ?? '']);
            fputcsv($handle, []);
            fputcsv($handle, ['Code', 'Name', 'Uses', 'Given back', 'Discount given', 'Held now', 'Budget', 'Currency']);

            foreach ($report['coupons'] as $row) {
                fputcsv($handle, [
                    $row['code'], $row['name'], $row['uses'], $row['returned'],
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
     * @return array{0: CouponModule, 1: CarbonImmutable|null, 2: CarbonImmutable|null}
     */
    protected function filters(Request $request): array
    {
        $module = CouponModule::tryFrom($request->string('module')->toString()) ?? CouponModule::Package;

        if ($module === CouponModule::Wholesale && ! config('payment.platform_coupons')) {
            $module = CouponModule::Package;
        }

        $day = function (string $value): ?CarbonImmutable {
            return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
                ? CarbonImmutable::parse($value, (string) config('app.timezone'))
                : null;
        };

        return [$module, $day($request->string('from')->toString()), $day($request->string('to')->toString())];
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
