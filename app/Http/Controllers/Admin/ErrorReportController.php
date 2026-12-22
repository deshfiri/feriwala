<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Audit\Models\ErrorReport;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Admin → Error reports: every technical error a person was shown a
 * reference for, so support can find what happened from the reference they
 * read out. Read-only, for whoever may read the activity log; the details
 * (exception, where, trace) never reach the person who hit the error.
 */
class ErrorReportController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request): Response
    {
        $actor = $request->user();

        abort_unless(
            $actor instanceof User
                && ! CatalogPolicy::isBusinessIdentity($actor)
                && $actor->can(PermissionCatalogue::name(PermissionModule::Audit, PermissionAction::ViewAuditLogs)),
            403,
        );

        $search = trim((string) $request->query('search', ''));

        return Inertia::render('admin/error-reports/index', [
            'reports' => ErrorReport::query()
                ->with('user:id,name,email')
                ->tap(fn (Builder $query) => Search::in($query, $search, [
                    Search::code('error_reports.reference'),
                    Search::text('error_reports.url'),
                    Search::text('error_reports.exception'),
                ]))
                ->latest('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString()
                ->through(fn (ErrorReport $report) => [
                    'reference' => $report->reference,
                    'status' => $report->status,
                    'exception' => $report->exception,
                    'message' => $report->message,
                    'location' => $report->location,
                    'trace' => $report->trace,
                    'method' => $report->method,
                    'url' => $report->url,
                    'route' => $report->route,
                    'user' => $report->user === null ? null : ['name' => $report->user->name, 'email' => (string) $report->user->email],
                    'ip' => $report->ip,
                    'created_at' => $report->created_at->toIso8601String(),
                ]),
            'filters' => ['search' => $search],
        ]);
    }
}
