<?php

namespace App\Domain\Website\Actions;

use App\Domain\StoreUpdate\Models\StoreInstallation;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionProblem;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Jobs\CheckWebsiteConnection;
use App\Domain\Website\Jobs\FollowWebsiteAddress;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\WebsiteAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Support\Collection;

/**
 * Partner storefront connections put right without a person (2026-12-18).
 *
 * Every few minutes ({@see handle()}), for each website being synchronised:
 *
 *   1. **A refresh for what was missed.** A storefront drops everything it has
 *      cached on a website event and reads it again from the API, so one
 *      delivered refresh makes good every product, stock and category change that
 *      did not arrive; when it lands, those failures are resolved
 *      ({@see AttemptWebhookDelivery}). Sent again at most once an hour while
 *      the store cannot be reached, and never while one is on its way.
 *   2. **Given-up deliveries sent again** once the store can be reached, for
 *      what a refresh does not carry (orders, payments, deliveries, returns):
 *      only the newest about each order or payment, and none once something
 *      newer about it has landed or is on its way, so an old status never
 *      overwrites a newer one; at most {@see AUTO_RETRIES} times each, an hour
 *      apart, the same event so the store can tell it from a new one. After
 *      that a person decides.
 *   3. **A long wait cut short.** A delivery waiting hours for its next attempt
 *      is tried now once another delivery has landed since its last attempt:
 *      proof the store takes deliveries again. An API call is not that proof;
 *      a store can call out while its webhook address is broken.
 *   4. **Health worked out again**, so no state is left stale
 *      ({@see RecomputeWebsiteConnectionHealth}).
 *
 * Once a day ({@see refreshAll()}) every such website is sent a refresh,
 * whatever happened, so nothing a lost or merged delivery left behind lasts
 * more than a day.
 */
class RecoverWebsiteConnections
{
    /** A refresh is sent again at most this often while the store cannot be reached. */
    public const REFRESH_EVERY_MINUTES = 60;

    /** How many times the platform sends a given-up delivery again by itself. */
    public const AUTO_RETRIES = 3;

    /** A next attempt further away than this is brought forward once the store is back. */
    public const LONG_WAIT_MINUTES = 30;

    /** A store flagged as needing a person is sent a signed test this often (and at once on a new version). */
    public const CHECK_EVERY_MINUTES = 60;

    public function __construct(
        protected RecomputeWebsiteConnectionHealth $health,
        protected AnnounceWebsiteUpdated $announce,
        protected RetryWebhookDelivery $retry,
        protected RepointWebhookEndpoint $repoint,
        protected WebsiteAddresses $addresses,
        protected CacheFactory $cache,
    ) {}

    /**
     * @return array{checked: int, refreshed: int, retried: int, hurried: int}
     */
    public function handle(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $counts = ['checked' => 0, 'refreshed' => 0, 'retried' => 0, 'hurried' => 0];

        $this->syncing(function (Website $website) use (&$counts, $now) {
            $counts['checked']++;

            if ($this->wantsRefresh($website, $now) && $this->announce->handle($website) !== null) {
                $counts['refreshed']++;
                $website->refresh();
            }

            $this->checkWhatNeededAPerson($website);
            $counts['retried'] += $this->retryGivenUp($website, $now);
            $counts['hurried'] += $this->hurry($website, $now);
            $this->followTheWebsite($website);

            $this->health->handle($website->id, $now);
        });

        return $counts;
    }

    /**
     * @return int how many websites were sent a refresh
     */
    public function refreshAll(): int
    {
        $sent = 0;

        $this->syncing(function (Website $website) use (&$sent) {
            if (! $this->refreshOnItsWay($website) && $this->announce->handle($website) !== null) {
                $sent++;
            }
        });

        return $sent;
    }

    /**
     * Something a refresh makes good was given up on, none is on its way, and
     * none was sent within the hour.
     */
    protected function wantsRefresh(Website $website, CarbonImmutable $now): bool
    {
        // A refresh that was itself given up on is not a reason for another:
        // the next one is the daily one.
        $missed = SyncQueueFailure::query()
            ->where('website_id', $website->id)
            ->unresolved()
            ->whereIn('webhook_delivery_id', WebhookDelivery::query()
                ->where('website_id', $website->id)
                ->whereIn('event_type', array_values(array_diff($this->refreshable(), [WebhookEvent::WebsiteUpdated->value])))
                ->select('id'))
            ->exists();

        if (! $missed || $this->refreshOnItsWay($website)) {
            return false;
        }

        $lastRefresh = WebhookDelivery::query()
            ->where('website_id', $website->id)
            ->where('event_type', WebhookEvent::WebsiteUpdated->value)
            ->max('created_at');

        return $lastRefresh === null
            || CarbonImmutable::parse($lastRefresh)->lessThanOrEqualTo($now->subMinutes(self::REFRESH_EVERY_MINUTES));
    }

    protected function refreshOnItsWay(Website $website): bool
    {
        return WebhookDelivery::query()
            ->where('website_id', $website->id)
            ->where('event_type', WebhookEvent::WebsiteUpdated->value)
            ->whereIn('state', [WebhookDeliveryState::Pending->value, WebhookDeliveryState::Retrying->value])
            ->exists();
    }

    /**
     * Given-up deliveries a refresh does not carry, sent again once the store
     * has been heard from since they were given up on.
     */
    protected function retryGivenUp(Website $website, CarbonImmutable $now): int
    {
        $heardFrom = $website->lastHeardFrom();

        if ($heardFrom === null) {
            return 0;
        }

        /** @var Collection<int, SyncQueueFailure> $failures */
        $failures = SyncQueueFailure::query()
            ->where('website_id', $website->id)
            ->unresolved()
            ->where('kind', SyncQueueFailure::KIND_WEBHOOK)
            ->where('failed_at', '<', $heardFrom)
            ->where('retry_count', '<', self::AUTO_RETRIES)
            ->where(fn ($query) => $query
                ->whereNull('last_retried_at')
                ->orWhere('last_retried_at', '<=', $now->subMinutes(self::REFRESH_EVERY_MINUTES)))
            // Only the newest about each order or payment: an older one behind
            // a newer delivery is never sent, so it never takes a place in
            // the batch either.
            ->whereIn('webhook_delivery_id', WebhookDelivery::query()
                ->from('webhook_deliveries as given')
                ->where('given.website_id', $website->id)
                ->where('given.state', WebhookDeliveryState::Failed->value)
                ->whereNotIn('given.event_type', $this->refreshable())
                ->whereNotExists(fn ($newer) => $newer
                    ->selectRaw('1')
                    ->from('webhook_deliveries as newer')
                    ->whereColumn('newer.website_id', 'given.website_id')
                    ->whereColumn('newer.subject_type', 'given.subject_type')
                    ->whereColumn('newer.subject_id', 'given.subject_id')
                    ->whereColumn('newer.id', '>', 'given.id'))
                ->select('given.id'))
            ->with('delivery')
            ->orderBy('failed_at')
            ->limit(20)
            ->get();

        $sent = 0;

        foreach ($failures as $failure) {
            if ($failure->delivery === null || $this->superseded($failure->delivery)) {
                continue;
            }

            try {
                $this->retry->handle($failure->delivery, null);
                $sent++;
            } catch (WebsiteRefused) {
                // Sent again, or resolved, by someone else in the meantime.
            }
        }

        return $sent;
    }

    /**
     * A website whose address changed since its store was connected (its own
     * domain went live, say) has its webhook moved there, once a signed test
     * there is acknowledged (D85); at most hourly, by {@see RepointWebhookEndpoint}.
     */
    /**
     * A store flagged as needing a person (a secret it does not hold, a
     * firewall, an old version) may since have been put right, by a store
     * update or by its owner, and nothing new may be on its way to show it.
     * It is sent a signed test: once an hour, and at once when it reports a
     * new version (Project Owner, 2026-12-18: "action required" must clear by
     * itself). Off the scheduler, on the webhooks queue.
     */
    protected function checkWhatNeededAPerson(Website $website): void
    {
        if (WebsiteConnectionProblem::tryFrom((string) $website->connection_problem)?->needsAPerson() !== true) {
            return;
        }

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->where('is_active', true)->first();

        if ($endpoint === null) {
            return;
        }

        $version = (string) StoreInstallation::query()->where('website_id', $website->id)->value('version');

        if (! $this->cache->store()->add("website-check:{$website->id}:{$version}", true, CarbonImmutable::now()->addMinutes(self::CHECK_EVERY_MINUTES))) {
            return;
        }

        CheckWebsiteConnection::dispatch($endpoint->id);
    }

    protected function followTheWebsite(Website $website): void
    {
        // Only a store that answered that it moved or is gone: a working
        // webhook is left where it is.
        if (! in_array($website->connection_problem, [WebsiteConnectionProblem::Moved->value, WebsiteConnectionProblem::NotFound->value], true)) {
            return;
        }

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->where('is_active', true)->first();
        $primary = $this->addresses->hosts($website)[0] ?? null;

        if ($endpoint === null || $primary === null) {
            return;
        }

        $host = strtolower((string) parse_url($endpoint->url, PHP_URL_HOST));
        $path = rtrim((string) parse_url($endpoint->url, PHP_URL_PATH), '/');

        // A store's own address keeps the path it answers at; anything else (a
        // bare domain typed by hand, a misspelt path, or a path this store does
        // not answer at) is tried at the path every store answers at.
        $target = 'https://'.$primary.($host !== $primary && in_array($path, RepointWebhookEndpoint::PATHS, true) ? $path : ConnectStore::WEBHOOK_PATH);

        if ($target === $endpoint->url) {
            return;
        }

        FollowWebsiteAddress::dispatch($endpoint->id, $target);
    }

    /**
     * Something newer about the same order, payment or delivery is on its way,
     * or another given-up one is newer: only the newest is worth sending.
     */
    protected function superseded(WebhookDelivery $delivery): bool
    {
        if ($delivery->subject_type === null || $delivery->subject_id === null) {
            return false;
        }

        return WebhookDelivery::query()
            ->where('website_id', $delivery->website_id)
            ->where('subject_type', $delivery->subject_type)
            ->where('subject_id', $delivery->subject_id)
            ->where('id', '>', $delivery->id)
            ->exists();
    }

    /**
     * A delivery waiting a long time for its next attempt is tried now, when
     * another delivery has landed since that attempt failed.
     */
    protected function hurry(Website $website, CarbonImmutable $now): int
    {
        if ($website->last_delivery_at === null) {
            return 0;
        }

        return WebhookDelivery::query()
            ->where('website_id', $website->id)
            ->where('state', WebhookDeliveryState::Retrying->value)
            ->where('next_retry_at', '>', $now->addMinutes(self::LONG_WAIT_MINUTES))
            ->where('dispatched_at', '<', $website->last_delivery_at)
            ->update(['next_retry_at' => $now]);
    }

    /**
     * @return list<string>
     */
    protected function refreshable(): array
    {
        return array_values(array_map(
            fn (WebhookEvent $event): string => $event->value,
            array_filter(WebhookEvent::cases(), fn (WebhookEvent $event): bool => $event->refreshedByTheWebsite()),
        ));
    }

    /**
     * Every open website whose changes are pushed out and which has somewhere to push them.
     *
     * @param  callable(Website): void  $each
     */
    protected function syncing(callable $each): void
    {
        Website::query()
            ->open()
            ->ofOpenAccounts()
            ->whereIn('id', WebsiteWebhookEndpoint::query()->where('is_active', true)->select('website_id'))
            ->chunkById(100, function (Collection $websites) use ($each) {
                foreach ($websites as $website) {
                    /** @var Website $website */
                    if ($website->status->acceptsSync()) {
                        $each($website);
                    }
                }
            });
    }
}
