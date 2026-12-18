<?php

namespace App\Domain\Website\Actions;

use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Domain\Website\WebsiteAddresses;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Factory as CacheFactory;

/**
 * A store that moved keeps receiving updates (owner decision, D85).
 *
 * A store's address changes after it is connected: its own domain goes live,
 * the hosting sends every request to `www.`, a temporary address is retired.
 * Banij never follows a redirect with signed data (D3). Instead, where the store
 * says it moved, Banij switches the webhook address by itself, and only when:
 *
 *   - the new address is HTTPS, on a host of this same website (its own domain
 *     or its platform address, as {@see WebsiteAddresses} holds them) or the
 *     `www.`/bare twin of the host it was connected at;
 *   - its path is one a storefront receives webhooks on;
 *   - a signed test sent there now is acknowledged by the storefront
 *     ({@see TestWebhookEndpoint}).
 *
 * The secret stays as it is; the switch is in the activity log; updates
 * waiting for the store are sent again at once. Tried at most once an hour for
 * a website and an address.
 */
class RepointWebhookEndpoint
{
    /** The paths a storefront receives webhooks on. */
    public const PATHS = ['/webhooks/banij-api', '/webhook/banij-api', '/webhooks/feriwala'];

    public const TRY_EVERY_MINUTES = 60;

    public function __construct(
        protected WebsiteAddresses $addresses,
        protected TestWebhookEndpoint $test,
        protected RecordAuditLog $audit,
        protected CacheFactory $cache,
    ) {}

    /**
     * @return bool whether the endpoint now points at `$location`
     */
    public function handle(WebsiteWebhookEndpoint $endpoint, string $location): bool
    {
        $endpoint->loadMissing('website');
        $url = $this->candidate($endpoint, $location);

        if ($url === null || $url === $endpoint->url) {
            return false;
        }

        if (! $this->cache->store()->add('webhook-repoint:'.$endpoint->website_id.':'.sha1($url), true, CarbonImmutable::now()->addMinutes(self::TRY_EVERY_MINUTES))) {
            return false;
        }

        if (! TestWebhookEndpoint::acknowledged($this->test->handle($endpoint, $url))) {
            return false;
        }

        $before = $endpoint->url;
        $endpoint->forceFill(['url' => $url])->save();

        $this->audit->handle(new AuditEntry(
            action: 'website.webhook_repointed',
            actorType: 'system',
            auditableType: Website::class,
            auditableId: $endpoint->website_id,
            before: ['url' => $before],
            after: ['url' => $url],
            accountId: $endpoint->website->business_account_id,
            module: 'website',
        ));

        Website::query()->whereKey($endpoint->website_id)->update([
            'connection_problem' => null, 'connection_problem_since' => null, 'connection_problem_detail' => null,
        ]);

        // What was waiting for the store goes to its new address now.
        WebhookDelivery::query()
            ->where('website_id', $endpoint->website_id)
            ->where('state', WebhookDeliveryState::Retrying->value)
            ->update(['next_retry_at' => CarbonImmutable::now()]);

        return true;
    }

    /**
     * The address to switch to, normalised, or null when it may not be used.
     */
    public function candidate(WebsiteWebhookEndpoint $endpoint, string $location): ?string
    {
        $base = parse_url($endpoint->url);
        $parts = parse_url(trim($location));

        if (! is_array($parts) || ! is_array($base)) {
            return null;
        }

        // A relative answer ("/webhooks/banij-api") keeps the host it was sent to.
        $host = strtolower((string) ($parts['host'] ?? $base['host'] ?? ''));
        $scheme = $parts['scheme'] ?? 'https';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && $parts['port'] !== 443) || isset($parts['query'])
            || ! in_array($path, self::PATHS, true)) {
            return null;
        }

        $current = strtolower((string) ($base['host'] ?? ''));

        return in_array($host, $this->ownHosts($endpoint), true) ? 'https://'.$host.$path : null;
    }

    /**
     * The hosts this website's webhook may be at: its own, the one it was
     * connected at, and the `www.`/bare twin of each.
     *
     * @return list<string>
     */
    public function ownHosts(WebsiteWebhookEndpoint $endpoint): array
    {
        $endpoint->loadMissing('website');
        $hosts = [...$this->addresses->hosts($endpoint->website), strtolower((string) parse_url($endpoint->url, PHP_URL_HOST))];

        foreach ($hosts as $host) {
            $hosts[] = str_starts_with($host, 'www.') ? substr($host, 4) : 'www.'.$host;
        }

        return array_values(array_unique(array_filter($hosts)));
    }
}
