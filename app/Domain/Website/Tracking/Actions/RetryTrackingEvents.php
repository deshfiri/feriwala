<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Website\Jobs\DeliverTrackingEvent;
use App\Domain\Website\Models\TrackedEvent;
use Illuminate\Database\Eloquent\Builder;

/**
 * Send failed events again, by hand: one event, or every failed one of a
 * website (or of one of its integrations). The attempt count starts over.
 */
class RetryTrackingEvents
{
    /**
     * @param  Builder<TrackedEvent>  $failed  already scoped to what the caller may retry
     */
    public function handle(Builder $failed): int
    {
        $ids = (clone $failed)->where('status', TrackedEvent::FAILED)->limit(1000)->pluck('id');

        TrackedEvent::query()->whereIn('id', $ids)->update([
            'status' => TrackedEvent::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
            'last_error' => null,
        ]);

        foreach ($ids as $id) {
            DeliverTrackingEvent::dispatch((int) $id);
        }

        return $ids->count();
    }
}
