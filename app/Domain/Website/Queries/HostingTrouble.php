<?php

namespace App\Domain\Website\Queries;

use App\Domain\Website\Actions\RecomputeWebsiteConnectionHealth;
use App\Domain\Website\Models\WebhookLog;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whether Banij cannot even connect to a store's hosting, and what to ask its
 * host (D93).
 *
 * A store that answers with an error, or slowly, was reached: that is the
 * store's own trouble. This is the other kind, where no connection opens at
 * all: a firewall, a server that is off, or hosting without a route to Banij.
 * Only the host can put it right, and the shop may still open for visitors.
 *
 * Said only on evidence, from the record of every attempt:
 *
 *   - every attempt at the webhook's present address since the last one that
 *     got further failed to connect, over at least an hour;
 *   - another store has taken an update since, so it is not Banij's own network.
 */
class HostingTrouble
{
    /** Failing to connect for this long is not a restart or a passing fault. */
    public const LASTING_MINUTES = 60;

    /** How a connection that never opened reads in the record. */
    protected const NEVER_CONNECTED = [
        'cURL error 7:%',
        'cURL error 28: Failed to connect%',
        'cURL error 28: Connection timed out%',
    ];

    /**
     * @return array{since: string, silent: bool, message: string}|null
     */
    public function of(Website $website): ?array
    {
        if (! $website->status->acceptsSync()) {
            return null;
        }

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->where('is_active', true)->first();

        if ($endpoint === null) {
            return null;
        }

        $attempts = fn (): Builder => WebhookLog::query()
            ->where('website_id', $website->id)
            ->where('url', $endpoint->url)
            // A signed test the store took is not in the record, only here.
            ->when($website->last_delivery_at, fn (Builder $query, $landed) => $query->where('created_at', '>', $landed));

        $gotFurther = $attempts()
            ->where(fn (Builder $query) => $query
                ->whereNotNull('response_status')
                ->orWhereNull('error')
                ->orWhereNot(fn (Builder $query) => $this->neverConnected($query)))
            ->max('id');

        $failed = $attempts()->when($gotFurther, fn (Builder $query, $id) => $query->where('id', '>', $id));
        $first = $failed->clone()->oldest('id')->first();
        $last = $failed->clone()->latest('id')->first();

        if ($first === null || $last === null
            || $first->created_at->diffInMinutes($last->created_at) < self::LASTING_MINUTES
            || ! $this->othersAreReached($website, $first)) {
            return null;
        }

        $silent = $website->last_api_seen_at === null
            || $website->last_api_seen_at->lessThan(now()->subHours(RecomputeWebsiteConnectionHealth::SILENT_HOURS));

        return [
            'since' => $first->created_at->toIso8601String(),
            'silent' => $silent,
            'message' => $this->message((string) parse_url($endpoint->url, PHP_URL_HOST), $silent),
        ];
    }

    /**
     * @param  Builder<WebhookLog>  $query
     */
    protected function neverConnected(Builder $query): void
    {
        foreach (self::NEVER_CONNECTED as $reads) {
            $query->orWhere('error', 'like', $reads);
        }
    }

    protected function othersAreReached(Website $website, WebhookLog $since): bool
    {
        return Website::query()
            ->whereKeyNot($website->id)
            ->where('last_delivery_at', '>', $since->created_at)
            ->exists();
    }

    /** What the partner sends their host: only what Banij saw, and what to check. */
    protected function message(string $store, bool $silent): string
    {
        $hub = (string) parse_url(url('/'), PHP_URL_HOST);
        $lines = $silent ? ['opening', 'incoming', 'silent', 'check', 'outgoing', 'address'] : ['opening', 'incoming', 'check', 'address'];

        return implode("\n\n", array_map(
            fn (string $line): string => (string) __('website.connection.hosting.message.'.$line, ['store' => $store, 'hub' => $hub]),
            $lines,
        ));
    }
}
