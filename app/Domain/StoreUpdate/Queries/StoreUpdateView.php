<?php

namespace App\Domain\StoreUpdate\Queries;

use App\Domain\StoreUpdate\Enums\StoreUpdateStatus;
use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\StoreUpdate\Models\StoreRelease;
use App\Domain\StoreUpdate\Models\StoreRollout;
use App\Domain\StoreUpdate\Models\StoreUpdate;
use App\Domain\Website\Models\Website;
use Illuminate\Support\Collection;

/**
 * How a store's update reads, the same for staff and for the partner (D51):
 * what happened in words, and when the store was last asked and last heard.
 */
class StoreUpdateView
{
    public function __construct(protected EligibleStores $stores) {}

    /**
     * @return array<string, mixed>
     */
    public function row(StoreUpdate $update): array
    {
        $rollout = $update->rollout;

        return [
            'id' => $update->id,
            'status' => $update->status->value,
            'status_label' => __('store_updates.statuses.'.($update->wants === StoreUpdate::ROLLBACK && $update->status === StoreUpdateStatus::Working ? 'going_back' : $update->status->value)),
            'tone' => $update->status->tone(),
            'is_open' => ! $update->status->isFinished(),
            'going_back' => $update->wants === StoreUpdate::ROLLBACK,
            'version' => $rollout->release->version,
            'from_version' => $update->from_version,
            'kind' => $rollout->kind,
            'kind_label' => __('store_updates.kinds.'.$rollout->kind),
            'reason' => self::reason($update),
            'detail' => $update->detail,
            'attempt' => $update->attempt,
            'asks' => $update->asks,
            'started_at' => $update->created_at?->toIso8601String(),
            'asked_at' => $update->asked_at?->toIso8601String(),
            'heard_at' => $update->heard_at?->toIso8601String(),
            'finished_at' => $update->finished_at?->toIso8601String(),
        ];
    }

    public static function reason(StoreUpdate $update): ?string
    {
        $reason = $update->reason ?? ($update->status->isFinished() ? null : ($update->step ?? ($update->heard_at === null && $update->asks > 0 ? 'waiting_for_answer' : null)));

        if ($reason === null) {
            return null;
        }

        $key = 'store_updates.reasons.'.$reason;
        $text = __($key);

        return $text === $key ? str_replace('_', ' ', $reason) : $text;
    }

    /**
     * The latest update of each of these stores, by website id.
     *
     * @param  iterable<int>  $websiteIds
     * @return Collection<int, StoreUpdate>
     */
    public function latestOf(iterable $websiteIds): Collection
    {
        $ids = collect($websiteIds)->all();

        return StoreUpdate::query()
            ->with('rollout.release')
            ->whereIn('id', StoreUpdate::query()->selectRaw('max(id)')->whereIn('website_id', $ids)->groupBy('website_id'))
            ->get()
            ->keyBy('website_id');
    }

    /**
     * What a partner sees about their own store's version, and may do about it.
     *
     * @return array<string, mixed>
     */
    public function forWebsite(Website $website): array
    {
        /** @var StoreInstallation|null $installed */
        $installed = StoreInstallation::query()->where('website_id', $website->id)->first();
        $newest = StoreRelease::newestReleased();
        $latest = $this->latestOf([$website->id])->get($website->id);
        $connected = $this->stores->query()->whereKey($website->id)->exists();
        $available = $installed !== null && $newest !== null && $newest->isNewerThan($installed->version);

        return [
            'connected' => $connected,
            'version' => $installed?->version,
            'seen_at' => $installed?->seen_at->toIso8601String(),
            // What its hosting lacks to update itself, in words, or null.
            'needs' => $installed?->needsInWords(),
            'newest' => $newest === null ? null : [
                'version' => $newest->version,
                'notes' => $newest->notes,
                'released_at' => $newest->released_at?->toIso8601String(),
            ],
            'update_available' => $available,
            'auto_update' => $website->store_auto_update,
            // Shown until it is over, and afterwards while it is the latest word.
            'update' => $latest === null ? null : $this->row($latest),
            'can_update' => $connected && $available && ($latest === null || $latest->status->isFinished()),
        ];
    }

    /**
     * Counts of each kind of outcome in one sending.
     *
     * @return array{total: int, waiting: int, at_work: int, updated: int, trouble: int, other: int}
     */
    public static function tally(StoreRollout $rollout): array
    {
        $tally = ['total' => 0, 'waiting' => 0, 'at_work' => 0, 'updated' => 0, 'trouble' => 0, 'other' => 0];

        foreach ($rollout->updates()->selectRaw('status, count(*) as n')->groupBy('status')->get() as $row) {
            $n = (int) $row->getAttribute('n');
            /** @var StoreUpdateStatus $status */
            $status = $row->status;
            $tally['total'] += $n;
            $tally[match (true) {
                $status === StoreUpdateStatus::Waiting => 'waiting',
                ! $status->isFinished() => 'at_work',
                $status === StoreUpdateStatus::Updated => 'updated',
                $status->isTrouble() => 'trouble',
                default => 'other',
            }] += $n;
        }

        return $tally;
    }
}
