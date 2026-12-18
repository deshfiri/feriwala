<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Access\Enums\PermissionModule;
use App\Domain\Access\PermissionCatalogue;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\Actions\RetryTrackingEvents;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Every storefront's marketing and tracking integrations in one place: which
 * are on and healthy, events sent, pending, failed and deduplicated, the
 * latest errors, product feed fetches, and retrying what failed.
 *
 * `website.manage_integrations`. Shows no credential and no event payload.
 */
class TrackingMonitorController extends Controller
{
    /** Integrations shown at a time. */
    private const INTEGRATIONS_PER_PAGE = 10;

    public function index(Request $request): Response
    {
        Gate::authorize($this->ability());

        $since = now()->subDay();

        $totals = TrackedEvent::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('platform, status, count(*) as total, sum(duplicates) as duplicates')
            ->groupBy('platform', 'status')
            ->get();

        $search = mb_substr(trim($request->string('search')->toString()), 0, 100);
        $term = '%'.addcslashes($search, '%_\\').'%';

        /*
         * Ten at a time, narrowed by the shop's name or address (2026-12-18:
         * it was one table of up to five hundred rows).
         */
        $integrations = WebsiteTrackingIntegration::query()
            ->with('website:id,public_id,name,subdomain,domain')
            ->when($search !== '', fn (Builder $query) => $query->whereHas('website', fn (Builder $website) => $website->where(fn (Builder $match) => $match
                ->where('name', 'ilike', $term)
                ->orWhere('subdomain', 'ilike', $term)
                ->orWhere('domain', 'ilike', $term))))
            ->orderByDesc('is_enabled')
            ->orderBy('website_id')
            ->orderBy('id')
            ->paginate(self::INTEGRATIONS_PER_PAGE)
            ->withQueryString();

        $failedByIntegration = TrackedEvent::query()
            ->where('status', TrackedEvent::FAILED)
            ->whereIn('integration_id', array_map(fn (WebsiteTrackingIntegration $integration) => $integration->id, $integrations->items()))
            ->selectRaw('integration_id, count(*) as total')
            ->groupBy('integration_id')
            ->pluck('total', 'integration_id');

        return Inertia::render('admin/marketing-tracking', [
            'totals' => $totals->map(fn ($row) => [
                'platform' => $row->platform->value,
                'status' => (string) $row->status,
                'total' => (int) $row->getAttribute('total'),
                'duplicates' => (int) $row->getAttribute('duplicates'),
            ])->values()->all(),
            'pending_queue' => TrackedEvent::query()->where('status', TrackedEvent::PENDING)->count(),
            'integrations' => $integrations->through(fn (WebsiteTrackingIntegration $integration) => [
                'id' => $integration->public_id,
                'platform' => $integration->platform->value,
                'website' => ['id' => $integration->website->public_id, 'name' => $integration->website->name, 'host' => $integration->website->host()],
                'enabled' => $integration->is_enabled,
                'server_ready' => $integration->sendsServerEvents(),
                'status' => $integration->status,
                'last_success_at' => $integration->last_success_at?->toIso8601String(),
                'last_failure_at' => $integration->last_failure_at?->toIso8601String(),
                'last_error' => $integration->last_error,
                'failed' => (int) ($failedByIntegration[$integration->id] ?? 0),
                'feed_last_fetched_at' => $integration->feed_last_fetched_at?->toIso8601String(),
                'feed_item_count' => $integration->feed_item_count,
            ]),
            'integration_search' => $search,
            'recent_errors' => TrackedEvent::query()
                ->with('website:id,public_id,name')
                ->where('status', TrackedEvent::FAILED)
                ->latest('updated_at')
                ->limit(25)
                ->get()
                ->map(fn (TrackedEvent $event) => [
                    'id' => $event->public_id,
                    'website' => $event->website->name,
                    'platform' => $event->platform->value,
                    'event' => $event->platform_event,
                    'error' => $event->last_error,
                    'attempts' => $event->attempts,
                    'updated_at' => $event->updated_at->toIso8601String(),
                ])->all(),
        ]);
    }

    /** Retry failed events: one integration's (`integration`), or every one. */
    public function retry(Request $request, RetryTrackingEvents $retry): RedirectResponse
    {
        Gate::authorize($this->ability());

        $query = TrackedEvent::query();

        if ($request->filled('integration')) {
            $integration = WebsiteTrackingIntegration::query()->where('public_id', (string) $request->input('integration'))->firstOrFail();
            $query->where('integration_id', $integration->id);
        }

        $count = $retry->handle($query);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('tracking.flash.retried', ['count' => $count])]);

        return back();
    }

    protected function ability(): string
    {
        return PermissionCatalogue::name(PermissionModule::Website, PermissionAction::ManageIntegrations);
    }
}
