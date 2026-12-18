<?php

namespace App\Domain\Website\Actions;

use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Enums\WebsiteConnectionProblem;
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

        $lastDelivered = $website->last_delivery_at;

        // News about orders and news about the catalogue are judged apart: a
        // catalogue update landing says nothing about the order updates a
        // store cannot read (D85).
        $troubled = $this->troubledIn($websiteId, $this->orderEvents(true), $now)
            || $this->troubledIn($websiteId, $this->orderEvents(false), $now)
            // What only a person can put right counts at once, not after
            // hours of retries (D85).
            || ($website->connection_problem !== null
                && WebsiteConnectionProblem::tryFrom($website->connection_problem)?->needsAPerson() === true);

        $lastContact = $website->lastHeardFrom();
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
        }

        // Staff hear only of a major problem (Project Owner, 2026-12-18): a
        // store that has received nothing and been silent for a whole day,
        // after every repair was tried. A store that is up but slow to take
        // updates is shown on the Websites page, never sent.
        if ($health === WebsiteConnectionHealth::Failing
            && ($lastDelivered === null || $lastDelivered->lessThan($now->subHours(self::NOT_RECEIVING_HOURS)))
            && $this->troubledSince($websiteId, $lastDelivered)?->lessThanOrEqualTo($now->subHours(self::NOT_RECEIVING_HOURS))) {
            $this->staff->handle($website, NotifyStaffAboutWebsite::FAILING);
        }

        return $health;
    }

    /**
     * Something sent after the last update of this kind that landed has been
     * given up on, or has been retried for more than half an hour.
     *
     * @param  list<string>  $events
     */
    protected function troubledIn(int $websiteId, array $events, CarbonImmutable $now): bool
    {
        $delivered = WebhookDelivery::query()
            ->where('website_id', $websiteId)
            ->where('state', WebhookDeliveryState::Delivered->value)
            ->whereIn('event_type', $events)
            ->max('delivered_at');
        $since = $delivered === null ? null : CarbonImmutable::parse($delivered);

        return SyncQueueFailure::query()
            ->where('website_id', $websiteId)
            ->unresolved()
            ->whereIn('webhook_delivery_id', WebhookDelivery::query()->where('website_id', $websiteId)->whereIn('event_type', $events)->select('id'))
            ->when($since, fn ($query, CarbonImmutable $after) => $query->where('failed_at', '>', $after))
            ->exists()
            || WebhookDelivery::query()
                ->where('website_id', $websiteId)
                ->where('state', WebhookDeliveryState::Retrying->value)
                ->whereIn('event_type', $events)
                ->where('created_at', '<=', $now->subMinutes(self::SUSTAINED_MINUTES))
                ->when($since, fn ($query, CarbonImmutable $after) => $query->where('created_at', '>', $after))
                ->exists();
    }

    /**
     * The events about orders and their money, or the rest.
     *
     * @return list<string>
     */
    protected function orderEvents(bool $orders): array
    {
        return array_values(array_map(
            fn (WebhookEvent $event): string => $event->value,
            array_filter(WebhookEvent::cases(), fn (WebhookEvent $event): bool => $event->concernsAnOrder() === $orders),
        ));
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
