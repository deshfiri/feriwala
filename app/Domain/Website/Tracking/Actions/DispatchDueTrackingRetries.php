<?php

namespace App\Domain\Website\Tracking\Actions;

use App\Domain\Website\Jobs\DeliverTrackingEvent;
use App\Domain\Website\Models\TrackedEvent;

/**
 * Queue every event whose next attempt is due (run every minute). The schedule
 * lives in the rows, so a restarted worker loses nothing.
 */
class DispatchDueTrackingRetries
{
    public function handle(int $limit = 500): int
    {
        $due = TrackedEvent::query()
            ->where('status', TrackedEvent::PENDING)
            ->whereNotNull('next_attempt_at')
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit($limit)
            ->pluck('id');

        foreach ($due as $id) {
            DeliverTrackingEvent::dispatch((int) $id);
        }

        return $due->count();
    }
}
