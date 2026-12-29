<?php

namespace App\Domain\Website\Actions;

use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebsiteStatus;
use App\Domain\Website\Jobs\DeliverWebhook;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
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
 *
 * **A first delivery whose job was lost is queued too** (2026-12-18). One
 * still pending that long after it was queued never ran: without this it
 * waited forever, and every later change to the same product was merged into
 * it and never sent either.
 */
class DispatchDueWebhookRetries
{
    /** A retry queued this long ago that has still not run is queued again. */
    public const REQUEUE_AFTER_MINUTES = 15;

    /** A lost first delivery older than this is not sent any more. */
    public const PENDING_WITHIN_DAYS = 7;

    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();

        $lost = $now->subMinutes(self::REQUEUE_AFTER_MINUTES);

        /** @var list<int> $ids */
        $ids = WebhookDelivery::query()
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $retrying) => $retrying
                    ->where('state', WebhookDeliveryState::Retrying->value)
                    ->where('next_retry_at', '<=', $now)
                    ->where(fn (Builder $due) => $due
                        ->whereNull('dispatched_at')
                        ->orWhereColumn('dispatched_at', '<', 'next_retry_at')
                        ->orWhere('dispatched_at', '<=', $lost)))
                ->orWhere(fn (Builder $pending) => $pending
                    ->where('state', WebhookDeliveryState::Pending->value)
                    ->where('created_at', '<=', $lost)
                    // Recent, and to a website still synchronised: a lost
                    // delivery to a shop closed long ago is not worth sending.
                    ->where('created_at', '>=', $now->subDays(self::PENDING_WITHIN_DAYS))
                    ->whereIn('website_id', Website::query()
                        ->ofOpenAccounts()
                        ->whereIn('status', array_map(
                            fn (WebsiteStatus $status): string => $status->value,
                            array_filter(WebsiteStatus::cases(), fn (WebsiteStatus $status): bool => $status->acceptsSync()),
                        ))
                        ->select('id'))
                    ->where(fn (Builder $queued) => $queued
                        ->whereNull('dispatched_at')
                        ->orWhere('dispatched_at', '<=', $lost))))
            ->orderByRaw('COALESCE(next_retry_at, created_at)')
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
