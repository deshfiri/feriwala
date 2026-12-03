<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\StoreUpdate\Actions\ManageStoreRollout;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Exceptions\StoreUpdateRefused;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\StoreUpdate\Queries\EligibleStores;
use App\Domain\Website\Models\Website;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * Admin → Websites → Store updates (D49). Read by staff who read websites.
 * Changed by a Super Admin, with a fresh code from their two-step app for
 * everything that sets stores working.
 */
class StoreUpdateController extends Controller
{
    public const PER_PAGE = 25;

    public function __construct(
        protected ManageStoreRollout $manage,
        protected EligibleStores $stores,
    ) {}

    public function index(Request $request): Response
    {
        Gate::authorize('viewAny', Website::class);

        $rollout = StoreRollout::open() ?? $this->latest();
        $search = mb_substr(trim($request->string('search')->toString()), 0, 120);
        $status = $request->string('status')->toString();
        $status = StoreUpdateStatus::tryFrom($status) === null ? null : $status;
        $ready = StoreRelease::query()->where('status', StoreRelease::READY)->orderByDesc('version_order')->first();

        return Inertia::render('admin/store-updates/index', [
            'set_up' => (array) config('store_updates.public_keys') !== [],
            'release' => $ready === null ? null : $this->releaseRow($ready),
            'releases' => StoreRelease::query()->orderByDesc('version_order')->limit(10)->get()->map(fn (StoreRelease $release) => $this->releaseRow($release))->all(),
            'rollout' => $rollout === null ? null : $this->rolloutRow($rollout),
            'counts' => $this->counts(),
            'stores' => $this->storeRows($rollout, $search, $status),
            'filters' => ['search' => $search === '' ? null : $search, 'status' => $status],
            'statuses' => array_map(fn (StoreUpdateStatus $case) => ['value' => $case->value, 'label' => __('store_updates.statuses.'.$case->value)], StoreUpdateStatus::cases()),
            'test_stores' => $ready === null || StoreRollout::open() !== null ? [] : $this->testStores($ready),
            'can' => ['manage' => $this->mayManage($request->user())],
        ]);
    }

    public function test(Request $request, string $release): RedirectResponse
    {
        $actor = $this->confirmed($request);
        $validated = $request->validate(['website' => ['required', 'string', 'max:26']]);
        /** @var StoreRelease $found */
        $found = StoreRelease::query()->where('public_id', $release)->firstOrFail();
        /** @var Website $website */
        $website = Website::query()->where('public_id', $validated['website'])->firstOrFail();

        return $this->done(fn () => $this->manage->test($found, $website, $actor), 'test_started');
    }

    public function send(Request $request, string $rollout): RedirectResponse
    {
        $actor = $this->confirmed($request);

        return $this->done(fn () => $this->manage->sendToAll($this->rollout($rollout), $actor), 'sent');
    }

    /** Pause, resume, end, or take every store back. */
    public function change(Request $request, string $rollout): RedirectResponse
    {
        $action = (string) $request->validate(['action' => ['required', Rule::in(['pause', 'resume', 'end', 'go_back'])]])['action'];
        // Holding back needs to be quick; setting stores working needs the code.
        $actor = in_array($action, ['pause', 'end'], true) ? $this->manager($request) : $this->confirmed($request);
        $found = $this->rollout($rollout);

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

    public function withdraw(Request $request, string $release): RedirectResponse
    {
        $actor = $this->manager($request);
        /** @var StoreRelease $found */
        $found = StoreRelease::query()->where('public_id', $release)->firstOrFail();

        return $this->done(fn () => $this->manage->withdraw($found, $actor), 'withdrawn');
    }

    protected function latest(): ?StoreRollout
    {
        /** @var StoreRollout|null $rollout */
        $rollout = StoreRollout::query()->latest('id')->first();

        return $rollout;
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
            'status' => $release->status,
            'status_label' => __('store_updates.release_statuses.'.$release->status),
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
        $rollout->load(['release', 'testWebsite:id,name', 'sentBy:id,name']);
        $by = $rollout->updates()->selectRaw('group_number, status, count(*) as n')->groupBy('group_number', 'status')->get();
        $groups = [];

        foreach ($by as $row) {
            $number = (int) $row->group_number;
            $groups[$number] ??= ['number' => $number, 'total' => 0, 'updated' => 0, 'trouble' => 0, 'open' => 0];
            $n = (int) $row->getAttribute('n');
            $groups[$number]['total'] += $n;
            $groups[$number]['updated'] += $row->status === StoreUpdateStatus::Updated ? $n : 0;
            $groups[$number]['trouble'] += $row->status->isTrouble() ? $n : 0;
            $groups[$number]['open'] += $row->status->isFinished() ? 0 : $n;
        }

        ksort($groups);

        return [
            'id' => $rollout->public_id,
            'version' => $rollout->release->version,
            'status' => $rollout->status->value,
            'status_label' => __('store_updates.rollout_statuses.'.$rollout->status->value),
            'tone' => $rollout->status->tone(),
            'is_open' => $rollout->status->isOpen(),
            'current_group' => $rollout->current_group,
            'test_store' => $rollout->testWebsite?->name,
            'test_passed' => $rollout->updates()->where('group_number', 0)->where('status', StoreUpdateStatus::Updated)->exists(),
            'sent_by' => $rollout->sentBy?->name,
            'sent_at' => $rollout->sent_at?->toIso8601String(),
            'finished_at' => $rollout->finished_at?->toIso8601String(),
            'groups' => array_values($groups),
        ];
    }

    /**
     * @return array{stores: int, ready: int, without_updater: int}
     */
    protected function counts(): array
    {
        $stores = $this->stores->query()->count();
        $ready = $this->stores->query()->whereIn('id', StoreInstallation::query()->select('website_id'))->count();

        return ['stores' => $stores, 'ready' => $ready, 'without_updater' => $stores - $ready];
    }

    /**
     * @return array<string, mixed> one page
     */
    protected function storeRows(?StoreRollout $rollout, string $search, ?string $status): array
    {
        $websites = $this->stores->query()
            ->with('businessAccount:id,name')
            ->when($search !== '', fn (Builder $query) => $query->where(fn (Builder $inner) => $inner
                ->where('name', 'ilike', "%{$search}%")
                ->orWhere('domain', 'ilike', "%{$search}%")
                ->orWhere('subdomain', 'ilike', "%{$search}%")))
            ->when($status !== null, fn (Builder $query) => $query->whereIn('id', StoreUpdate::query()
                ->where('store_rollout_id', $rollout === null ? 0 : $rollout->id)->where('status', $status)->select('website_id')))
            ->orderBy('name')
            ->paginate(self::PER_PAGE)
            ->withQueryString();
        $ids = $websites->getCollection()->pluck('id');
        $versions = StoreInstallation::query()->whereIn('website_id', $ids)->get()->keyBy('website_id');
        $updates = $rollout === null ? collect() : $rollout->updates()->whereIn('website_id', $ids)->get()->keyBy('website_id');

        return $websites->through(function (Website $website) use ($versions, $updates, $rollout): array {
            $installed = $versions->get($website->id);
            $update = $updates->get($website->id);

            return [
                'id' => $website->public_id,
                'name' => $website->name,
                'partner' => $website->businessAccount->name,
                'version' => $installed?->version,
                'seen_at' => $installed?->seen_at->toIso8601String(),
                'update' => $update === null ? null : [
                    'id' => $update->id,
                    'status_label' => __('store_updates.statuses.'.$update->status->value),
                    'tone' => $update->status->tone(),
                    'reason' => self::reason($update),
                    'detail' => $update->detail,
                    'group' => $update->group_number,
                    'can_try_again' => $update->status->canTryAgain() && $update->reason !== 'asked' && ($rollout?->status->begins() ?? false),
                    'can_go_back' => $update->status === StoreUpdateStatus::Updated && ($rollout?->status->isOpen() ?? false),
                ],
            ];
        })->toArray();
    }

    protected static function reason(StoreUpdate $update): ?string
    {
        $reason = $update->reason ?? ($update->status->isFinished() ? null : $update->step);

        if ($reason === null) {
            return null;
        }

        $key = 'store_updates.reasons.'.$reason;
        $text = __($key);

        return $text === $key ? str_replace('_', ' ', $reason) : $text;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    protected function testStores(StoreRelease $release): array
    {
        $older = StoreInstallation::query()->get(['website_id', 'version'])
            ->filter(fn (StoreInstallation $installed) => StoreRelease::orderOf($installed->version) < $release->version_order)
            ->pluck('version', 'website_id');

        return array_values($this->stores->query()->whereIn('id', $older->keys())->orderBy('name')->limit(500)->get(['id', 'public_id', 'name'])
            ->map(fn (Website $website) => ['value' => $website->public_id, 'label' => $website->name.' ('.$older[$website->id].')'])->all());
    }

    protected function rollout(string $publicId): StoreRollout
    {
        /** @var StoreRollout $rollout */
        $rollout = StoreRollout::query()->with('release')->where('public_id', $publicId)->firstOrFail();

        return $rollout;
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
