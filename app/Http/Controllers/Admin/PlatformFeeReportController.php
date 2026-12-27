<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Reporting\Data\PlatformFeeReportFilters;
use App\Domain\Reporting\Queries\PlatformFeeReport;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Finance → Platform fees (D140): what the fee brought in over a period, what was
 * given back and what is still to come. Read only, for whoever may see the dashboard's
 * revenue (`report.view`). The rates themselves are set in {@see PlatformFeeController}.
 */
class PlatformFeeReportController extends Controller
{
    public function __construct(protected PlatformFeeReport $report) {}

    public function index(Request $request): Response
    {
        $reader = $request->user();

        abort_unless($reader instanceof User && $reader->can(PermissionCatalogue::name(PermissionModule::Report, PermissionAction::View)), 403);

        $filters = PlatformFeeReportFilters::fromRequest($request);

        return Inertia::render('admin/platform-fees/index', [
            'filters' => $filters->toArray(),
            'figures' => fn () => $this->report->figures($filters),
            'records' => fn () => $this->report->paginate($filters, $reader),
            'choices' => fn () => $this->report->choices(),
        ]);
    }
}
