<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\StoreUpdate\Actions\AdvanceStoreRollout;
use App\Domain\StoreUpdate\Actions\ManageStoreRollout;
use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\StoreUpdate\Queries\EligibleStores;
use App\Domain\StoreUpdate\Queries\StoreUpdateView;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Admin → Websites → Store updates (D49, D51). Read by staff who read websites.
 * Changed by a Super Admin, with a fresh code from their two-step app for
 * everything that sets stores working.
 */
class StoreUpdateController extends Controller
{
    public const PER_PAGE = 25;

    /** What the stores list can be narrowed to. */
    public const SHOWS = ['behind', 'current', 'manual', 'working', 'trouble', 'auto_off'];

    public function __construct(
        protected ManageStoreRollout $manage,
        protected EligibleStores $stores,
        protected StoreUpdateView $view,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Website::class);

        $search = mb_substr(trim($request->string('search')->toString()), 0, 120);
        $show = $request->string('show')->toString();
        $show = in_array($show, self::SHOWS, true) ? $show : null;
        $newest = StoreRelease::newestReady();
        $versions = StoreInstallation::query()->whereIn('website_id', $this->stores->query()->select('id'))->pluck('version', 'website_id');

        return Inertia::render('admin/store-updates/index', [
            'set_up' => (array) config('store_updates.public_keys') !== [],
            'health' => $this->health(),
            'newest' => $newest === null ? null : $this->newest($newest, $versions->all()),
            'released' => StoreRelease::newestReleased()?->version,
            'releases' => StoreRelease::query()->orderByDesc('version_order')->limit(10)->get()->map(fn (StoreRelease $release) => $this->releaseRow($release))->all(),
            'rollouts' => [
                'open' => StoreRollout::open()->map(fn (StoreRollout $rollout) => $this->rolloutRow($rollout))->values()->all(),
                'recent' => StoreRollout::query()->with('release')->whereNotIn('status', RolloutStatus::open())->latest('id')->limit(6)->get()
                    ->map(fn (StoreRollout $rollout) => $this->rolloutRow($rollout))->all(),
            ],
            'counts' => $this->counts($newest, $versions->all()),
            'stores' => $this->storeRows($newest, $versions->all(), $search, $show),
            'filters' => ['search' => $search === '' ? null : $search, 'show' => $show],
            'can' => ['manage' => $this->mayManage($request->user())],
        ]);
    }

    /** Send a version to the stores chosen, or to every store that is behind. */
    public function push(Request $request, string $release): RedirectResponse
    {
        $actor = $this->confirmed($request);
        $validated = $request->validate([
            'scope' => ['required', Rule::in(['chosen', 'behind'])],
            'websites' => ['required_if:scope,chosen', 'array', 'max:500'],
            'websites.*' => ['string', 'max:26'],
        ]);
        $found = $this->findRelease($release);
        $ids = $validated['scope'] === 'behind'
            ? $this->behind($found)
            : Website::query()->whereIn('public_id', (array) ($validated['websites'] ?? []))->pluck('id')->map(fn ($id) => (int) $id)->all();

        try {
            $planned = $this->manage->push($found, $ids, $actor);
        } catch (StoreUpdateRefused $refused) {
            throw ValidationException::withMessages(['action' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('store_updates.done.pushed', $planned['queued'], [
            'count' => $planned['queued'], 'version' => $found->version,
        ]).$this->leftOut($planned)]);

        return back();
    }

    /** Every store may have it: those that update automatically get it one by one. */
    public function release(Request $request, string $release): RedirectResponse
    {
        $actor = $this->confirmed($request);
        $found = $this->findRelease($release);

        try {
            $queued = $this->manage->release($found, $actor);
        } catch (StoreUpdateRefused $refused) {
            throw ValidationException::withMessages(['action' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('store_updates.done.released', $queued, ['count' => $queued, 'version' => $found->version])]);

        return back();
    }

    /** Pause, carry on, end, or take every store back. */
    public function change(Request $request, string $rollout): RedirectResponse
    {
        $action = (string) $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'end', 'go_back'])]])['action'];
        // Holding back needs to be quick; setting stores working needs the code.
        $actor = in_array($action, ['pause', 'end'], true) ? $this->manager($request) : $this->confirmed($request);
        /** @var StoreRollout $found */
        $found = StoreRollout::query()->with('release')->where('public_id', $rollout)->firstOrFail();

        return $this->done(fn () => match ($action) {
            'pause' => $this->manage->pause($found, $actor),
            'resume' => $this->manage->resume($found, $actor),
            'end' => $this->manage->end($found, $actor),
            default => $this->manage->goBack($found, $actor),
        }, $action);
    }

    public function store(Request $request, int $update): RedirectResponse
    {
        $actor = $this->confirmed($request);
        $action = $request->validate(['action' => ['required', Rule::in(['try_again', 'go_back'])]])['action'];
        /** @var StoreUpdate $found */
        $found = StoreUpdate::query()->with(['rollout.release', 'website'])->findOrFail($update);

        return $this->done(fn () => $action === 'try_again' ? $this->manage->tryAgain($found, $actor) : $this->manage->goBackAt($found, $actor), 'store_asked');
    }

    /** Whether new versions are installed on these stores once released. */
    public function autoUpdate(Request $request): RedirectResponse
    {
        $actor = $this->manager($request);
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'websites' => ['required', 'array', 'max:500'],
            'websites.*' => ['string', 'max:26'],
        ]);
        $ids = $this->stores->query()->whereIn('public_id', $validated['websites'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $changed = $this->manage->setAutoUpdate($ids, (bool) $validated['enabled'], $actor);

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('store_updates.done.'.($validated['enabled'] ? 'auto_on' : 'auto_off'), $changed, ['count' => $changed])]);

        return back();
    }

    public function withdraw(Request $request, string $release): RedirectResponse
    {
        $actor = $this->manager($request);

        return $this->done(fn () => $this->manage->withdraw($this->findRelease($release), $actor), 'withdrawn');
    }

    /**
     * Whether the scheduler and a queue worker are doing their part: without
     * them stores are asked once, or never, and nothing says why.
     *
     * @return array{scheduler_quiet: bool, worker_quiet: bool, scheduler_seen: string|null, worker_seen: string|null}
     */
    protected function health(): array
    {
        $quiet = CarbonImmutable::now()->subMinutes((int) config('store_updates.quiet_minutes'));
        $schedulerSeen = Cache::get(AdvanceStoreRollout::SCHEDULER_SEEN);
        $workerSeen = Cache::get(AdvanceStoreRollout::WORKER_SEEN);
        $pending = StoreUpdate::query()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked, StoreUpdateStatus::Working])
            ->where('created_at', '<', $quiet)->exists();

        return [
            'scheduler_quiet' => $pending && (! is_string($schedulerSeen) || CarbonImmutable::parse($schedulerSeen)->isBefore($quiet)),
            // Asked, and the ask was never sent: nobody is working the queue.
            'worker_quiet' => StoreUpdate::query()->where('status', StoreUpdateStatus::Asked)->where('asks', 0)->where('updated_at', '<', $quiet)->exists(),
            'scheduler_seen' => is_string($schedulerSeen) ? $schedulerSeen : null,
            'worker_seen' => is_string($workerSeen) ? $workerSeen : null,
        ];
    }

    /**
     * @param  array<int, string>  $versions
     * @return array<string, mixed>
     */
    protected function newest(StoreRelease $release, array $versions): array
    {
        $release->loadMissing('releasedBy:id,name');
        $behind = array_filter($versions, fn (string $version) => $release->isNewerThan($version));
        $auto = $this->stores->query()->whereIn('id', array_keys($behind))->where('store_auto_update', true)->count();

        return [
            ...$this->releaseRow($release),
            'released_at' => $release->released_at?->toIso8601String(),
            'released_by' => $release->releasedBy?->name,
            'tried' => ManageStoreRollout::tried($release),
            'behind' => count($behind),
            'auto' => $auto,
            'can_release' => $release->released_at === null && ManageStoreRollout::tried($release)
                && (StoreRelease::newestReleased()->version_order ?? 0) < $release->version_order,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function releaseRow(StoreRelease $release): array
    {
        return [
            'id' => $release->public_id,
            'version' => $release->version,
            'notes' => $release->notes,
            'status' => $release->isReleased() ? 'released' : $release->status,
            'status_label' => __('store_updates.release_statuses.'.($release->isReleased() ? 'released' : $release->status)),
            'size_mb' => round($release->size / 1_048_576, 1),
            'ready_at' => $release->ready_at?->toIso8601String(),
            'stores' => StoreInstallation::query()->where('version', $release->version)->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function rolloutRow(StoreRollout $rollout): array
    {
        $rollout->loadMissing(['release', 'startedBy:id,name']);
        $working = $rollout->updates()->with('website:id,name')->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->limit(3)->get();

        return [
            'id' => $rollout->public_id,
            'kind' => $rollout->kind,
            'kind_label' => __('store_updates.kinds.'.$rollout->kind),
            'version' => $rollout->release->version,
            'status' => $rollout->status->value,
            'status_label' => __('store_updates.rollout_statuses.'.$rollout->status->value),
            'tone' => $rollout->status->tone(),
            'is_open' => $rollout->status->isOpen(),
            'stopped_because' => $rollout->stopped_because,
            'started_by' => $rollout->startedBy?->name,
            'started_at' => $rollout->created_at->toIso8601String(),
            'finished_at' => $rollout->finished_at?->toIso8601String(),
            'tally' => StoreUpdateView::tally($rollout),
            'working' => $working->map(fn (StoreUpdate $update) => [
                'store' => $update->website->name,
                'what' => StoreUpdateView::reason($update) ?? __('store_updates.statuses.'.$update->status->value),
            ])->all(),
        ];
    }

    /**
     * @param  array<int, string>  $versions
     * @return array{stores: int, current: int, behind: int, without_updater: int, auto_off: int}
     */
    protected function counts(?StoreRelease $newest, array $versions): array
    {
        $stores = $this->stores->query()->count();
        $behind = $newest === null ? 0 : count(array_filter($versions, fn (string $version) => $newest->isNewerThan($version)));

        return [
            'stores' => $stores,
            'current' => count($versions) - $behind,
            'behind' => $behind,
            'without_updater' => $stores - count($versions),
            'auto_off' => $this->stores->query()->where('store_auto_update', false)->count(),
        ];
    }

    /**
     * @param  array<int, string>  $versions
     * @return array<string, mixed> one page
     */
    protected function storeRows(?StoreRelease $newest, array $versions, string $search, ?string $show): array
    {
        $behind = array_keys(array_filter($versions, fn (string $version) => $newest !== null && $newest->isNewerThan($version)));
        $latest = StoreUpdate::query()->selectRaw('max(id)')->groupBy('website_id');
        $websites = $this->stores->query()
            ->with('businessAccount:id,name')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('domain', 'ilike', "%{$search}%")
                ->orWhere('subdomain', 'ilike', "%{$search}%")))
            ->when($show === 'behind', fn (Builder $query) => $query->whereIn('id', $behind))
            ->when($show === 'current', fn (Builder $query) => $query->whereIn('id', array_diff(array_keys($versions), $behind)))
            ->when($show === 'manual', fn (Builder $query) => $query->whereNotIn('id', array_keys($versions)))
            ->when($show === 'auto_off', fn (Builder $query) => $query->where('store_auto_update', false))
            ->when($show === 'working', fn (Builder $query) => $query->whereIn('id', StoreUpdate::query()
                ->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->select('website_id')))
            ->when($show === 'trouble', fn (Builder $query) => $query->whereIn('id', StoreUpdate::query()->whereIn('id', $latest)
                ->whereIn('status', [StoreUpdateStatus::Failed, StoreUpdateStatus::RolledBack, StoreUpdateStatus::Unreachable, StoreUpdateStatus::Manual, StoreUpdateStatus::Skipped])
                ->select('website_id')))
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
        $ids = $websites->getCollection()->pluck('id');
        $installed = StoreInstallation::query()->whereIn('website_id', $ids)->get()->keyBy('website_id');
        $updates = $this->view->latestOf($ids);

        return $websites->through(function (Website $website) use ($installed, $updates, $newest): array {
            /** @var StoreInstallation|null $version */
            $version = $installed->get($website->id);
            /** @var StoreUpdate|null $update */
            $update = $updates->get($website->id);

            return [
                'id' => $website->public_id,
                'name' => $website->name,
                'partner' => $website->businessAccount->name,
                'address' => $website->domain ?? $website->subdomain,
                'version' => $version?->version,
                'php' => $version?->php,
                // What its hosting lacks to update itself, in words, or null.
                'needs' => $version?->needsInWords(),
                'seen_at' => $version?->seen_at->toIso8601String(),
                'behind' => $version !== null && $newest !== null && $newest->isNewerThan($version->version),
                'auto_update' => $website->store_auto_update,
                'update' => $update === null ? null : [
                    ...$this->view->row($update),
                    'can_try_again' => $update->status->canTryAgain() && $update->wants === StoreUpdate::INSTALL && $update->reason !== 'asked'
                        && $update->rollout->release->status === StoreRelease::READY,
                    'can_go_back' => $update->status === StoreUpdateStatus::Updated && $update->from_version !== null
                        && ! in_array($update->rollout->status, [RolloutStatus::GoingBack, RolloutStatus::WentBack], true),
                ],
            ];
        })->toArray();
    }

    /**
     * Every connected store with the updater that is behind this version.
     *
     * @return array<int, int>
     */
    protected function behind(StoreRelease $release): array
    {
        return StoreInstallation::query()->whereIn('website_id', $this->stores->query()->select('id'))->pluck('version', 'website_id')
            ->filter(fn (string $version) => $release->isNewerThan($version))
            ->keys()->map(fn ($id) => (int) $id)->values()->all();
    }

    /**
     * @param  array{queued: int, current: int, without_updater: int, busy: int}  $planned
     */
    protected function leftOut(array $planned): string
    {
        $parts = array_filter([
            $planned['current'] > 0 ? trans_choice('store_updates.left_out.current', $planned['current'], ['count' => $planned['current']]) : null,
            $planned['busy'] > 0 ? trans_choice('store_updates.left_out.busy', $planned['busy'], ['count' => $planned['busy']]) : null,
            $planned['without_updater'] > 0 ? trans_choice('store_updates.left_out.without_updater', $planned['without_updater'], ['count' => $planned['without_updater']]) : null,
        ]);

        return $parts === [] ? '' : ' '.implode(' ', $parts);
    }

    protected function findRelease(string $publicId): StoreRelease
    {
        /** @var StoreRelease $release */
        $release = StoreRelease::query()->where('public_id', $publicId)->firstOrFail();

        return $release;
    }

    protected function mayManage(mixed $user): bool
    {
        return $user instanceof User && $user->hasRole(PlatformRole::SuperAdmin->value);
    }

    protected function manager(Request $request): User
    {
        $user = $request->user();

        abort_unless($user instanceof User && $this->mayManage($user), 403);

        return $user;
    }

    /** The Super Admin, with a code from their two-step app entered just now. */
    protected function confirmed(Request $request): User
    {
        $user = $this->manager($request);
        $code = $request->validate(['code' => ['required', 'string', 'max:20']])['code'];

        if ($user->two_factor_secret === null || ! $user->hasEnabledTwoFactorAuthentication()
            || ! app(TwoFactorAuthenticationProvider::class)->verify(decrypt($user->two_factor_secret), preg_replace('/\s+/', '', $code) ?? '')) {
            throw ValidationException::withMessages(['code' => __('store_updates.wrong_code')]);
        }

        return $user;
    }

    /**
     * @param  callable(): mixed  $action
     */
    protected function done(callable $action, string $message): RedirectResponse
    {
        try {
            $action();
        } catch (StoreUpdateRefused $refused) {
            throw ValidationException::withMessages(['action' => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('store_updates.done.'.$message)]);

        return back();
    }
}
