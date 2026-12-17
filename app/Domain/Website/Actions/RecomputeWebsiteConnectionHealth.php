<?php

namespace App\Domain\Website\Actions;

use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use Carbon\CarbonImmutable;

/**
 * How a partner's storefront connection is behaving, from everything that
 * happened, not from the last webhook alone (P5-28, amended 2026-12-18).
 *
 * The connection is in trouble while something sent after the last delivery
 * that landed has not landed: a delivery retried for more than half an hour, or
 * one given up on. A delivery that lands afterwards shows the way through is
 * open again, whatever is still to be put right behind it
 * ({@see RecoverWebsiteConnections} puts that right).
 *
 * - **Healthy** with no trouble. A store that is quiet is still connected.
 * - **Degraded** with trouble while the store is still heard from, by an API
 *   call or a delivery, within six hours.
 * - **Failing** with trouble and nothing heard from the store for six hours.
 *
 * A store never heard from with nothing wrong is "not connected yet". Staff who look after websites are told when one starts failing, and
 * once a day while a running store has not taken an update for a day.
 */
class RecomputeWebsiteConnectionHealth
{
    /** Retrying for this long is trouble that lasts, not a blip during a restart. */
    public const SUSTAINED_MINUTES = 30;

    /** With trouble, no contact at all for this long is failing. */
    public const SILENT_HOURS = 6;

    /** A running store that has taken nothing for this long needs a person. */
    public const NOT_RECEIVING_HOURS = 24;

    public function __construct(
        protected NotifyStaffAboutWebsite $staff,
    ) {}

    public function handle(int $websiteId, ?CarbonImmutable $now = null): ?WebsiteConnectionHealth
    {
        $now ??= CarbonImmutable::now();

        /** @var Website|null $website */
        $website = Website::query()->find($websiteId);

        if ($website === null) {
            return null;
        }

        $delivered = WebhookDelivery::query()
            ->where('website_id', $websiteId)
            ->where('state', WebhookDeliveryState::Delivered->value)
            ->max('delivered_at');
        $lastDelivered = $delivered === null ? null : CarbonImmutable::parse($delivered);

        $troubled = SyncQueueFailure::query()
            ->where('website_id', $websiteId)
            ->unresolved()
            ->when($lastDelivered, fn ($query, CarbonImmutable $since) => $query->where('failed_at', '>', $since))
            ->exists()
            || WebhookDelivery::query()
                ->where('website_id', $websiteId)
                ->where('state', WebhookDeliveryState::Retrying->value)
                ->where('created_at', '<=', $now->subMinutes(self::SUSTAINED_MINUTES))
                ->when($lastDelivered, fn ($query, CarbonImmutable $since) => $query->where('created_at', '>', $since))
                ->exists();

        $lastContact = collect([$website->last_api_seen_at, $lastDelivered])->filter()->max();
        $everConnected = $lastContact !== null || $website->api_connected_at !== null || $website->webhook_connected_at !== null;

        if (! $troubled && ! $everConnected) {
            // Nothing wrong, and never heard from: not connected yet, whatever
            // an earlier reading left behind.
            if (in_array($website->connection_health, [WebsiteConnectionHealth::Degraded, WebsiteConnectionHealth::Failing], true)) {
                Website::query()->whereKey($websiteId)->update(['connection_health' => WebsiteConnectionHealth::Unknown->value]);
            }

            return null;
        }

        $silent = $lastContact === null || $lastContact->lessThan($now->subHours(self::SILENT_HOURS));

        $health = match (true) {
            $troubled && $silent => WebsiteConnectionHealth::Failing,
            $troubled => WebsiteConnectionHealth::Degraded,
            default => WebsiteConnectionHealth::Healthy,
        };

        if ($website->connection_health !== $health) {
            Website::query()->whereKey($websiteId)->update(['connection_health' => $health->value]);

            if ($health === WebsiteConnectionHealth::Failing) {
                $this->staff->handle($website, NotifyStaffAboutWebsite::FAILING);
            }
        }

        if ($health === WebsiteConnectionHealth::Degraded
            && ($lastDelivered === null || $lastDelivered->lessThan($now->subHours(self::NOT_RECEIVING_HOURS)))
            && $this->troubledSince($websiteId, $lastDelivered)?->lessThanOrEqualTo($now->subHours(self::NOT_RECEIVING_HOURS))) {
            $this->staff->handle($website, NotifyStaffAboutWebsite::NOT_RECEIVING);
        }

        return $health;
    }

    /**
     * When the oldest thing that has not landed since the last delivery was sent.
     */
    protected function troubledSince(int $websiteId, ?CarbonImmutable $lastDelivered): ?CarbonImmutable
    {
        $oldest = WebhookDelivery::query()
            ->where('website_id', $websiteId)
            ->whereIn('state', [WebhookDeliveryState::Retrying->value, WebhookDeliveryState::Failed->value])
            ->when($lastDelivered, fn ($query, CarbonImmutable $since) => $query->where('created_at', '>', $since))
            ->min('created_at');

        return $oldest === null ? null : CarbonImmutable::parse($oldest);
    }
}
