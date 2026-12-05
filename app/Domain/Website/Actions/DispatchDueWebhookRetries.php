<?php

namespace App\Domain\Website\Actions;

use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Domain\Website\Models\WebhookDelivery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * Send the retries that have come due (contract §7.3, P5-26).
 *
 * The backoff lives in the delivery record, so the schedule survives a worker
 * restart, a deploy, or a queue flushed in the middle of a twelve-hour wait.
 * Every minute this finds the deliveries whose next attempt is due and queues
 * them; the attempt itself re-checks the record under a row lock, so a retry
 * queued twice is sent once.
 *
 * **Queued once per due time.** A queued retry is stamped `dispatched_at`, and
 * is not queued again until its attempt has run and set a later
 * `next_retry_at`. Before this, a retry still waiting behind slow deliveries
 * was queued again every minute, up to 500 a minute, and the webhooks queue
 * filled with copies that do nothing. If a queued job is lost (a queue
 * flushed, a worker killed), the retry is queued again after
 * {@see self::REQUEUE_AFTER_MINUTES}.
 */
class DispatchDueWebhookRetries
{
    /** A retry queued this long ago that has still not run is queued again. */
    public const REQUEUE_AFTER_MINUTES = 15;

    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        /** @var list<int> $ids */
        $ids = WebhookDelivery::query()
            ->where('state', WebhookDeliveryState::Retrying->value)
            ->where('next_retry_at', '<=', $now)
            ->where(fn (Builder $query) => $query
                ->whereNull('dispatched_at')
                ->orWhereColumn('dispatched_at', '<', 'next_retry_at')
                ->orWhere('dispatched_at', '<=', $now->subMinutes(self::REQUEUE_AFTER_MINUTES)))
            ->orderBy('next_retry_at')
            ->limit(500)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->values()
            ->all();

        if ($ids === []) {
            return 0;
        }

        WebhookDelivery::query()->whereIn('id', $ids)->update(['dispatched_at' => $now]);

        foreach ($ids as $id) {
            DeliverWebhook::dispatch($id);
        }

        return count($ids);
    }
}
