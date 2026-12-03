<?php

namespace App\Domain\StoreUpdate\Actions;

use App\Domain\StoreUpdate\Enums\RolloutStatus;
use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Jobs\AskStoreToUpdate;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;

/**
 * Moves the sending of a version on by one look (D49): gives up on the silent,
 * stops when too many have trouble, asks the next, and begins the next group
 * once the one before has been well for long enough. Run every minute.
 */
class AdvanceStoreRollout
{
    public function handle(?StoreRollout $rollout = null): void
    {
        $rollout = $rollout === null ? StoreRollout::open() : $rollout->refresh();

        if ($rollout === null || ! $rollout->status->isOpen()) {
            return;
        }

        $this->giveUpOnSilent($rollout);
        $this->stopOnTrouble($rollout);
        $this->askAgain($rollout);

        if ($rollout->status->begins()) {
            $this->begin($rollout);
            $this->finishOrGoOn($rollout);
        }
    }

    public function ask(StoreUpdate $update): void
    {
        AskStoreToUpdate::dispatch($update->id);
    }

    protected function giveUpOnSilent(StoreRollout $rollout): void
    {
        $now = CarbonImmutable::now();

        foreach ($this->atWork($rollout) as $update) {
            if ($update->heard_at === null) {
                if ($update->asks >= (int) config('store_updates.asks')) {
                    $update->finish(StoreUpdateStatus::Unreachable, 'no_answer', $update->detail);
                }
            } elseif ($update->heard_at->isBefore($now->subMinutes((int) config('store_updates.silence')))
                || $update->asks >= (int) config('store_updates.most_asks')) {
                // Silent, or going round in circles.
                $update->finish(StoreUpdateStatus::Failed, 'went_silent');
            }
        }
    }

    protected function stopOnTrouble(StoreRollout $rollout): void
    {
        if ($rollout->status !== RolloutStatus::Running) {
            return;
        }

        $tried = $rollout->updates()->whereIn('status', [StoreUpdateStatus::Updated, StoreUpdateStatus::Failed, StoreUpdateStatus::RolledBack])
            ->where('wants', StoreUpdate::INSTALL)->count();
        $troubled = $rollout->updates()->whereIn('status', [StoreUpdateStatus::Failed, StoreUpdateStatus::RolledBack])
            ->where('wants', StoreUpdate::INSTALL)->count();
        $enough = max((int) config('store_updates.stop_at'), (int) ceil($tried * (int) config('store_updates.stop_at_percent') / 100));

        // Carried on after a stop: only new trouble stops it again.
        if ($troubled >= $enough && $rollout->updates()->whereIn('status', [StoreUpdateStatus::Failed, StoreUpdateStatus::RolledBack])
            ->where('finished_at', '>', $rollout->updated_at ?? $rollout->created_at)->exists()) {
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

    protected function begin(StoreRollout $rollout): void
    {
        $room = (int) config('store_updates.at_once') - $this->atWork($rollout)->count();

        if ($room <= 0) {
            return;
        }

        $next = $rollout->updates()
            ->where('status', StoreUpdateStatus::Waiting)
            ->when($rollout->status !== RolloutStatus::GoingBack, fn ($query) => $query->where('group_number', '<=', $rollout->current_group))
            ->orderBy('group_number')
            ->orderBy('id')
            ->limit($room)
            ->get();

        foreach ($next as $update) {
            $update->forceFill(['status' => StoreUpdateStatus::Asked, 'asked_at' => null])->save();
            $this->ask($update);
        }
    }

    protected function finishOrGoOn(StoreRollout $rollout): void
    {
        $open = [StoreUpdateStatus::Waiting, StoreUpdateStatus::Asked, StoreUpdateStatus::Working];

        if ($rollout->status === RolloutStatus::GoingBack) {
            if (! $rollout->updates()->whereIn('status', $open)->exists()) {
                $rollout->forceFill(['status' => RolloutStatus::WentBack, 'finished_at' => now()])->save();
            }

            return;
        }

        if ($rollout->status !== RolloutStatus::Running
            || $rollout->updates()->where('group_number', '<=', $rollout->current_group)->whereIn('status', $open)->exists()) {
            return;
        }

        if ($rollout->current_group >= StoreRollout::LAST_GROUP || ! $rollout->updates()->where('group_number', '>', $rollout->current_group)->whereIn('status', $open)->exists()) {
            $rollout->forceFill(['status' => RolloutStatus::Done, 'finished_at' => now()])->save();

            return;
        }

        $wait = (int) ((array) config('store_updates.waits'))[$rollout->current_group - 1];
        $last = $rollout->updates()->where('group_number', $rollout->current_group)->max('finished_at');

        if ($last === null || CarbonImmutable::parse($last)->addMinutes($wait)->isPast()) {
            $rollout->forceFill(['current_group' => $rollout->current_group + 1])->save();
            $this->begin($rollout);
        }
    }

    /**
     * @return Collection<int, StoreUpdate>
     */
    protected function atWork(StoreRollout $rollout): Collection
    {
        return $rollout->updates()->whereIn('status', [StoreUpdateStatus::Asked, StoreUpdateStatus::Working])->orderBy('id')->get();
    }
}
