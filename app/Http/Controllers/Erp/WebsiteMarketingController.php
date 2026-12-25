<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Concerns\ScopesWebsiteRoutes;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Actions\AnnounceWebsiteUpdated;
use App\Domain\Website\Models\TrackedEvent;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Domain\Website\Tracking\Actions\RetryTrackingEvents;
use App\Domain\Website\Tracking\Actions\SaveTrackingIntegration;
use App\Domain\Website\Tracking\Actions\TestTrackingIntegration;
use App\Domain\Website\Tracking\CodPurchaseTrigger;
use App\Domain\Website\Tracking\TrackingOptions;
use App\Domain\Website\Tracking\TrackingPlatform;
use App\Http\Controllers\Controller;
use App\Models\User;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Marketing & Tracking Integrations for one storefront: Google, Meta and
 * TikTok — settings, connection tests, test events, delivery and error logs,
 * and retrying failed events.
 *
 * Self-scoped like every website route: a partner sees and changes only their
 * own websites' integrations. **Saved secrets never reach the page**: the page
 * is told only whether each one is set.
 */
class WebsiteMarketingController extends Controller
{
    use ResolvesBusinessAccount, ScopesWebsiteRoutes;

    private const LOG_SIZE = 30;

    public function __construct(protected WebsiteOverview $overview) {}

    public function index(Request $request, string $website): Response
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $integrations = $record->trackingIntegrations()->get()->keyBy(fn (WebsiteTrackingIntegration $i) => $i->platform->value);
        // Its own address; none until Banij has set the domain up (D125).
        $host = $record->origin();

        return Inertia::render('websites/marketing', [
            'scope' => $this->scope(),
            'website' => $this->overview->frame($record),
            'options' => TrackingOptions::for($record),
            'triggers' => array_map(fn (CodPurchaseTrigger $trigger) => $trigger->value, CodPurchaseTrigger::cases()),
            'platforms' => array_map(function (TrackingPlatform $platform) use ($integrations, $record, $host) {
                /** @var WebsiteTrackingIntegration|null $integration */
                $integration = $integrations->get($platform->value);
                $counts = $integration === null ? collect() : TrackedEvent::query()
                    ->where('integration_id', $integration->id)
                    ->where('created_at', '>=', now()->subDays(7))
                    ->selectRaw('status, count(*) as total, sum(duplicates) as duplicates')
                    ->groupBy('status')
                    ->get();

                return [
                    'platform' => $platform->value,
                    'label' => $platform->label(),
                    'fields' => array_keys($platform->publicFields()),
                    'secret_fields' => array_keys($platform->secretFields()),
                    'choices' => $platform->choiceFields(),
                    'enabled' => (bool) $integration?->is_enabled,
                    'settings' => (object) ($integration->settings ?? []),
                    // Whether each secret is saved — never the secret.
                    'secrets_set' => (object) array_fill_keys(array_keys(array_filter(array_intersect_key(
                        $integration->credentials ?? [],
                        $platform->secretFields(),
                    ))), true),
                    'status' => $integration->status ?? WebsiteTrackingIntegration::NOT_TESTED,
                    'status_checked_at' => $integration?->status_checked_at?->toIso8601String(),
                    'last_success_at' => $integration?->last_success_at?->toIso8601String(),
                    'last_failure_at' => $integration?->last_failure_at?->toIso8601String(),
                    'last_error' => $integration?->last_error,
                    'feed_url' => $host === null ? null : $host.$platform->feedPath(),
                    'feed_last_fetched_at' => $integration?->feed_last_fetched_at?->toIso8601String(),
                    'feed_item_count' => $integration?->feed_item_count,
                    'offline_conversions_url' => $platform === TrackingPlatform::Google && $integration !== null && $integration->secret('offline_feed_key') !== ''
                        ? route('tracking.google-ads-offline', ['website' => $record->public_id, 'key' => $integration->secret('offline_feed_key')])
                        : null,
                    'counts' => [
                        'sent' => (int) $counts->firstWhere('status', TrackedEvent::SENT)?->getAttribute('total'),
                        'pending' => (int) $counts->firstWhere('status', TrackedEvent::PENDING)?->getAttribute('total'),
                        'failed' => (int) $counts->firstWhere('status', TrackedEvent::FAILED)?->getAttribute('total'),
                        'duplicates' => (int) $counts->sum('duplicates'),
                    ],
                    'log' => $integration === null ? [] : $integration->events()
                        ->latest('id')
                        ->limit(self::LOG_SIZE)
                        ->get()
                        ->map(fn (TrackedEvent $event) => [
                            'id' => $event->public_id,
                            'event' => $event->platform_event,
                            'source' => $event->source,
                            'status' => $event->status,
                            'attempts' => $event->attempts,
                            'duplicates' => $event->duplicates,
                            'error' => $event->last_error,
                            'response_status' => $event->response_status,
                            'is_test' => $event->is_test,
                            'created_at' => $event->created_at->toIso8601String(),
                            'sent_at' => $event->sent_at?->toIso8601String(),
                        ])->all(),
                ];
            }, TrackingPlatform::cases()),
        ]);
    }

    public function update(Request $request, string $website, string $platform, SaveTrackingIntegration $save): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $which = TrackingPlatform::from($platform);
        $validated = $request->validate($this->rules($which));

        $save->handle($record, $this->person($request), $which, $validated, array_values((array) ($validated['clear'] ?? [])));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('tracking.flash.saved', ['platform' => $which->label()])]);

        return back();
    }

    /** The website-wide choices: purchase trigger, consent mode, milestones. */
    public function options(Request $request, string $website): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $validated = $request->validate([
            'cod_purchase_trigger' => ['required', Rule::enum(CodPurchaseTrigger::class)],
            'consent_mode' => ['required', Rule::in(TrackingOptions::CONSENT_MODES)],
            'report_milestones' => ['sometimes', 'boolean'],
        ]);

        $before = TrackingOptions::for($record);
        $after = [
            'cod_purchase_trigger' => $validated['cod_purchase_trigger'],
            'consent_mode' => $validated['consent_mode'],
            'report_milestones' => (bool) ($validated['report_milestones'] ?? false),
        ];

        $record->forceFill(['tracking_options' => $after])->save();

        app(RecordAuditLog::class)->handle(new AuditEntry(
            action: 'website.tracking_options_saved',
            actorId: $this->person($request)->id,
            auditableType: Website::class,
            auditableId: $record->id,
            before: $before,
            after: $after,
            accountId: $record->business_account_id,
            module: 'website',
        ));

        app(AnnounceWebsiteUpdated::class)->handle($record);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('tracking.flash.options_saved')]);

        return back();
    }

    public function test(Request $request, string $website, string $platform, TestTrackingIntegration $test): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $integration = $this->integrationFor($record, TrackingPlatform::from($platform));
        $result = $request->input('kind') === 'event' ? $test->event($record, $integration) : $test->connection($integration);

        Inertia::flash('toast', $result->ok
            ? ['type' => 'success', 'message' => __($request->input('kind') === 'event' ? 'tracking.flash.event_sent' : 'tracking.flash.connected', ['platform' => $integration->platform->label()])]
            : ['type' => 'error', 'message' => __('tracking.flash.failed', ['platform' => $integration->platform->label(), 'error' => (string) $result->error])]);

        return back();
    }

    /** Send failed events again: one (`event`), or every failed one of the platform. */
    public function retry(Request $request, string $website, string $platform, RetryTrackingEvents $retry): RedirectResponse
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        $integration = $this->integrationFor($record, TrackingPlatform::from($platform));
        $query = TrackedEvent::query()->where('integration_id', $integration->id);

        if ($request->filled('event')) {
            $query->where('public_id', (string) $request->input('event'));
        }

        $count = $retry->handle($query);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('tracking.flash.retried', ['count' => $count])]);

        return back();
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    protected function rules(TrackingPlatform $platform): array
    {
        $rules = [
            'is_enabled' => ['required', 'boolean'],
            'clear' => ['sometimes', 'array'],
            'clear.*' => ['string', Rule::in(array_keys($platform->secretFields()))],
        ];

        foreach ($platform->publicFields() as $field => $pattern) {
            $rules[$field] = $field === 'sgtm_url'
                ? ['nullable', 'string', 'max:255', 'url:https']
                : ['nullable', 'string', 'max:255', ...($pattern !== null ? ['regex:'.$pattern] : [])];
        }

        foreach ($platform->secretFields() as $field => $pattern) {
            $rules[$field] = ['nullable', 'string', 'max:600', 'regex:'.$pattern];
        }

        foreach ($platform->choiceFields() as $field => $values) {
            $rules[$field] = ['nullable', Rule::in($values)];
        }

        // Turning a platform on needs its id.
        $rules['is_enabled'][] = function (string $attribute, mixed $value, Closure $fail) use ($platform): void {
            $request = request();
            $id = match ($platform) {
                TrackingPlatform::Google => $request->input('gtm_container_id') ?: $request->input('ga4_measurement_id') ?: $request->input('ads_conversion_id'),
                TrackingPlatform::Meta, TrackingPlatform::TikTok => $request->input('pixel_id'),
            };

            if (filter_var($value, FILTER_VALIDATE_BOOLEAN) && ($id === null || trim((string) $id) === '')) {
                $fail(__('tracking.errors.id_required', ['platform' => $platform->label()]));
            }
        };

        return $rules;
    }

    protected function integrationFor(Website $website, TrackingPlatform $platform): WebsiteTrackingIntegration
    {
        /** @var WebsiteTrackingIntegration|null $integration */
        $integration = $website->trackingIntegrations()->where('platform', $platform->value)->first();

        abort_if($integration === null, 404);

        return $integration;
    }

    protected function websiteFor(Request $request, string $website): Website
    {
        $record = $this->overview->findForAccount($this->businessAccountFor($request), $website);

        abort_if($record === null, 404);

        return $record;
    }

    protected function person(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
