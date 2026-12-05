<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Jobs\AskStoreToUpdate;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\StoreUpdate\Queries\EligibleStores;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Moves every sending on by one look (D49, D51): gives up on the silent, stops a
 * sending when stores in a row have trouble, asks those at work again, and lets
 * the next stores begin — one at a time across the sendings staff and releases
 * make, while a partner's own update and a store going back never wait.
 *
 * Run every minute by the scheduler ({@see tick()}), and straight after anything
 * that changes what is to be done, so the next store does not wait a minute.
 */
class AdvanceStoreRollout
{
    /** When the scheduler last looked (cache key). */
    public const SCHEDULER_SEEN = 'store-updates:scheduler-seen';

    /** When a queue worker last asked a store (cache key). */
    public const WORKER_SEEN = 'store-updates:worker-seen';

    public function __construct(protected EligibleStores $stores) {}

    /** The scheduler's minute: newly eligible stores join the release, then everything moves on. */
    public function tick(): void
    {
        Cache::forever(self::SCHEDULER_SEEN, CarbonImmutable::now()->toIso8601String());

        $this->offerReleased();
        $this->handle();
    }

    public function handle(): void
    {
        $rollouts = StoreRollout::open();

        foreach ($rollouts as $rollout) {
            $this->giveUpOnSilent($rollout);
            $this->stopOnTrouble($rollout);
            $this->askAgain($rollout);
        }

        $this->begin($rollouts->filter(fn (StoreRollout $rollout) => $rollout->status->begins()));

        foreach ($rollouts as $rollout) {
            $this->finish($rollout);
        }
    }

    public function ask(StoreUpdate $update): void
    {
        AskStoreToUpdate::dispatch($update->id);
    }

    /**
     * The newest released version, for every store that updates automatically
     * and is behind. A store that already had a go at this version — whatever
     * came of it — is not put in again by itself: never retried automatically.
     *
     * @return int stores added
     */
    public function offerReleased(): int
    {
        $release = StoreRelease::newestReleased();

        if ($release === null) {
            return 0;
        }

        $tried = StoreUpdate::query()->where('wants', StoreUpdate::INSTALL)
            ->whereIn('store_rollout_id', StoreRollout::query()->where('store_release_id', $release->id)->select('id'))
            ->select('website_id');
        $behind = StoreInstallation::query()
            ->whereIn('website_id', $this->stores->query()->where('store_auto_update', true)->whereNotIn('id', $tried)->select('id'))
            ->orderBy('website_id')
            ->pluck('version', 'website_id')
            ->filter(fn (string $version) => $release->isNewerThan($version))
            ->keys()->map(fn ($id) => (int) $id)->all();

        if ($behind === []) {
            return 0;
        }

        /** @var StoreRollout|null $rollout */
        $rollout = StoreRollout::query()->where('store_release_id', $release->id)->where('kind', StoreRollout::RELEASE)
            ->whereIn('status', RolloutStatus::open())->latest('id')->first();
        $rollout ??= StoreRollout::query()->create([
            'store_release_id' => $release->id, 'kind' => StoreRollout::RELEASE, 'status' => RolloutStatus::Running,
            'current_group' => 1, 'started_by' => $release->released_by, 'sent_by' => $release->released_by, 'sent_at' => CarbonImmutable::now(),
        ]);

        return app(ManageStoreRollout::class)->plan($rollout->setRelation('release', $release), $release, $behind)['queued'];
    }

    protected function giveUpOnSilent(StoreRollout $rollout): void
    {
        $now = CarbonImmutable::now();

        foreach ($this->atWork($rollout) as $update) {
            if ($update->heard_at === null) {
                if ($update->asks >= (int) config('store_updates.asks')) {
                    $update->finish(StoreUpdateStatus::Unreachable, 'no_answer', $update->detail);
                } elseif ($update->detail !== null && $update->asks >= (int) config('store_updates.refused_asks')) {
                    // Turned away each time, or never reached: the next store need not wait for it.
                    $update->finish(StoreUpdateStatus::Unreachable, 'turned_away', $update->detail);
                }
            } elseif ($update->heard_at->isBefore($now->subMinutes((int) config('store_updates.silence')))
                || $update->asks >= (int) config('store_updates.most_asks')) {
                // Silent, or going round in circles.
                $update->finish(StoreUpdateStatus::Failed, 'went_silent');
            }
        }
    }

    /**
     * Stops a sending when the last stores to try it in a row all had trouble
     * since it began or was carried on. One store's trouble is that store's.
     */
    protected function stopOnTrouble(StoreRollout $rollout): void
    {
        $inARow = max(1, (int) config('store_updates.stop_in_a_row'));

        if ($rollout->status !== RolloutStatus::Running || ! $rollout->stopsOnTrouble()) {
            return;
        }

        $last = $rollout->updates()
            ->where('wants', StoreUpdate::INSTALL)
            ->whereIn('status', [StoreUpdateStatus::Updated, StoreUpdateStatus::Failed, StoreUpdateStatus::RolledBack])
            ->when($rollout->sent_at !== null, fn ($query) => $query->where('finished_at', '>=', $rollout->sent_at))
            ->orderByDesc('finished_at')->orderByDesc('id')
            ->limit($inARow)
            ->pluck('status');

        if ($last->count() === $inARow && $last->every(fn (StoreUpdateStatus $status) => $status->isTrouble())) {
            $rollout->forceFill(['status' => RolloutStatus::Stopped, 'stopped_because' => 'trouble'])->save();
        }
    }

    /** Those at work are asked on, whatever happens to the rest: a store is never left half way. */
    protected function askAgain(StoreRollout $rollout): void
    {
        $due = CarbonImmutable::now()->subSeconds(50);

        foreach ($this->atWork($rollout) as $update) {
            $mayBegin = $update->heard_at !== null || $rollout->status->begins();

            if ($mayBegin && ($update->asked_at === null || $update->asked_at->isBefore($due))) {
                $this->ask($update);
            }
        }
    }

    /**
     * @param  Collection<int, StoreRollout>  $rollouts  those that may begin stores, oldest first
     */
    protected function begin(Collection $rollouts): void
    {
        $queued = $rollouts->filter(fn (StoreRollout $rollout) => $this->waitsItsTurn($rollout));
        $room = (int) config('store_updates.at_once') - StoreUpdate::query()
            ->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])
            ->whereIn('store_rollout_id', StoreRollout::query()->whereIn('status', RolloutStatus::open())
                ->whereIn('kind', [StoreRollout::PUSH, StoreRollout::RELEASE])->where('status', '!=', RolloutStatus::GoingBack)->select('id'))
            ->count();

        foreach ($rollouts as $rollout) {
            $waitsItsTurn = $queued->contains($rollout);

            if ($waitsItsTurn && $room <= 0) {
                continue;
            }

            $next = $rollout->updates()->where('status', StoreUpdateStatus::Waiting)->orderBy('id')
                ->when($waitsItsTurn, fn ($query) => $query->limit($room))
                ->get();

            foreach ($next as $update) {
                $update->forceFill(['status' => StoreUpdateStatus::Asked, 'asked_at' => null])->save();
                $this->ask($update);
            }

            if ($waitsItsTurn) {
                $room -= $next->count();
            }
        }
    }

    /** Staff and release sendings take turns; a partner's own store and a store going back do not. */
    protected function waitsItsTurn(StoreRollout $rollout): bool
    {
        return $rollout->kind !== StoreRollout::PARTNER && $rollout->status !== RolloutStatus::GoingBack;
    }

    protected function finish(StoreRollout $rollout): void
    {
        $rollout->refresh();

        if (! $rollout->status->begins()
            || $rollout->updates()->whereIn('status', [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->exists()) {
            return;
        }

        $rollout->forceFill([
            'status' => $rollout->status === RolloutStatus::GoingBack ? RolloutStatus::WentBack : RolloutStatus::Done,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * @return Collection<int, StoreUpdate>
     */
    protected function atWork(StoreRollout $rollout): Collection
    {
        return $rollout->updates()->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->orderBy('id')->get();
    }
}
