<?php

namespace App\Domain\Website\Actions;

use App\Domain\Access\Enums\PermissionAction;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebsiteConnectionHealth;
use App\Domain\Website\Exceptions\WebsiteRefused;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Integrations\Store\Exceptions\StorePlatformException;
use App\Integrations\Store\Support\OutboundAddressGuard;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Where a storefront is told things, and the secret it checks them with
 * (contract §7.2, P5-20).
 *
 * **One endpoint per website**, replaced in place when the address changes.
 * The address must be HTTPS on the standard port and must not point inside
 * the platform's own network: the ERP is about to POST signed data to whatever
 * this says, and an address of `localhost` or a private range is a way to make
 * the ERP call itself. Automatic paths resolve the name here and every address
 * it gives must be public ({@see OutboundAddressGuard}). Staff saving an address
 * by hand have it taken as given. Either way, delivery resolves it again before
 * every attempt and sends nothing to a private or unresolved host.
 *
 * The signing secret is shown once, like a credential secret, and rotation
 * keeps the previous one valid for verification for a window so the storefront
 * can roll it without dropping deliveries.
 */
class ManageWebhookEndpoint
{
    public function __construct(
        protected RecordAuditLog $audit,
        protected OutboundAddressGuard $guard,
    ) {}

    /**
     * Set the address, issuing a secret the first time.
     *
     * @param  bool  $acceptUnresolved  accept a name that does not resolve yet. Only for
     *                                  staff typing an address by hand, who know their DNS is
     *                                  still going live; every automatic path (connecting a
     *                                  store, rotating) keeps the strict default and skips the
     *                                  webhook rather than register one nobody can reach.
     * @param  bool  $asGiven  staff saving an address by hand: take it as given, with no host or
     *                         DNS check at all (only a plain HTTPS address is required). Nothing is
     *                         lost by it: {@see AttemptWebhookDelivery} checks the address again
     *                         before every send and posts nothing to a private or unresolved host,
     *                         so deliveries simply start once the domain's DNS points somewhere real.
     * @return array{endpoint: WebsiteWebhookEndpoint, secret: string|null}
     *
     * @throws WebsiteRefused
     */
    public function configure(Website $website, User $actor, string $url, bool $acceptUnresolved = false, bool $asGiven = false): array
    {
        if ($website->status->isTerminal()) {
            throw WebsiteRefused::notEditable();
        }

        $asGiven
            ? $this->assertHttps($url)
            : $this->assertDeliverable($url, $acceptUnresolved);

        $url = self::completeAddress($url);

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->first();
        $secret = null;

        if ($endpoint === null) {
            $secret = $this->newSecret();

            $endpoint = WebsiteWebhookEndpoint::create([
                'website_id' => $website->id,
                'url' => $url,
                'secret' => $secret,
                'secret_hint' => substr($secret, -4),
                'is_active' => true,
                'created_by' => $actor->id,
            ]);
        } else {
            $endpoint->forceFill(['url' => $url, 'is_active' => true])->save();
        }

        $this->clearProblem($website->id);

        $this->record($website, $actor, 'website.webhook_configured', ['url' => $url]);

        return ['endpoint' => $endpoint, 'secret' => $secret];
    }

    /**
     * A signing secret the operator can hand to the storefront, whatever state
     * the endpoint is in: rotated when one exists, otherwise the endpoint is
     * registered at the website's own address first. Connecting skips the
     * webhook when the storefront is not reachable yet, so there may be none.
     *
     * @return array{endpoint: WebsiteWebhookEndpoint, secret: string}
     *
     * @throws WebsiteRefused when there is no endpoint and the website's address cannot receive one
     */
    public function regenerate(Website $website, User $actor): array
    {
        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()->where('website_id', $website->id)->first();

        if ($endpoint !== null) {
            return ['endpoint' => $endpoint, 'secret' => $this->rotate($endpoint, $actor)];
        }

        // Staff pressed the button: register the website's own address as it is.
        // A website with no domain yet has no address to register (D125).
        if ($website->host() === null) {
            throw WebsiteRefused::noAddress();
        }

        $created = $this->configure($website, $actor, 'https://'.$website->host().ConnectStore::WEBHOOK_PATH, asGiven: true);

        return ['endpoint' => $created['endpoint'], 'secret' => (string) $created['secret']];
    }

    public function rotate(WebsiteWebhookEndpoint $endpoint, User $actor): string
    {
        $secret = $this->newSecret();

        $endpoint->forceFill([
            'previous_secret' => $endpoint->secret,
            'previous_secret_expires_at' => CarbonImmutable::now()
                ->addMinutes((int) config('website.api.rotation_grace_minutes', 1440)),
            'secret' => $secret,
            'secret_hint' => substr($secret, -4),
            'rotated_at' => CarbonImmutable::now(),
            // A new pair: what was known about the store and the old one starts over.
            'store_on_previous_secret_since' => null,
            'current_secret_tried_at' => null,
        ])->save();

        $this->clearProblem($endpoint->website_id);

        $endpoint->loadMissing('website');

        $this->record($endpoint->website, $actor, 'website.webhook_secret_rotated', [
            'previous_secret_expires_at' => $endpoint->previous_secret_expires_at?->toIso8601String(),
        ]);

        return $secret;
    }

    /**
     * Stop signing with the previous secret at once (D85): for a secret that
     * leaked. A store still on it refuses updates until it has the new one.
     */
    public function retirePrevious(WebsiteWebhookEndpoint $endpoint, User $actor): void
    {
        $endpoint->forceFill([
            'previous_secret' => null,
            'previous_secret_expires_at' => null,
            'store_on_previous_secret_since' => null,
            'current_secret_tried_at' => null,
        ])->save();

        $endpoint->loadMissing('website');

        $this->record($endpoint->website, $actor, 'website.webhook_previous_secret_retired', []);
    }

    /** What was known to be wrong with the webhook no longer holds. */
    protected function clearProblem(int $websiteId): void
    {
        Website::query()->whereKey($websiteId)->update([
            'connection_problem' => null, 'connection_problem_since' => null, 'connection_problem_detail' => null,
        ]);
    }

    public function disable(WebsiteWebhookEndpoint $endpoint, User $actor): void
    {
        $this->clearProblem($endpoint->website_id);

        // Nothing is sent now, so nothing is judged from sending (D85).
        Website::query()->whereKey($endpoint->website_id)->update(['connection_health' => WebsiteConnectionHealth::Unknown->value]);

        $endpoint->forceFill(['is_active' => false])->save();

        // What was waiting can no longer be sent: closed, not left retrying
        // into a failure a person is asked about (D85).
        WebhookDelivery::query()
            ->where('website_id', $endpoint->website_id)
            ->whereIn('state', [WebhookDeliveryState::Pending->value, WebhookDeliveryState::Retrying->value])
            ->update(['state' => WebhookDeliveryState::Failed->value, 'next_retry_at' => null, 'last_error' => 'The webhook was switched off.']);
        $endpoint->loadMissing('website');

        $this->record($endpoint->website, $actor, 'website.webhook_disabled', []);
    }

    /**
     * A plain HTTPS address with a host, and nothing more asked of it.
     *
     * @throws WebsiteRefused
     */
    /**
     * The address a store is told of changes at. A bare domain (or the shop's
     * home page) is completed with the path every store answers at; any other
     * path is kept as given, and a store that answers "not here" there is
     * tried at that path by the recovery pass (D85).
     */
    public static function completeAddress(string $url): string
    {
        $path = (string) parse_url($url, PHP_URL_PATH);

        return $path === '' || $path === '/' ? rtrim($url, '/').ConnectStore::WEBHOOK_PATH : $url;
    }

    protected function assertHttps(string $url): void
    {
        $parts = parse_url($url);

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === '') {
            throw WebsiteRefused::webhookAddressRefused('scheme');
        }
    }

    /**
     * @throws WebsiteRefused
     */
    protected function assertDeliverable(string $url, bool $acceptUnresolved = false): void
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || $host === '') {
            throw WebsiteRefused::webhookAddressRefused('scheme');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw WebsiteRefused::webhookAddressRefused('credentials');
        }

        if (isset($parts['port']) && $parts['port'] !== 443) {
            throw WebsiteRefused::webhookAddressRefused('port');
        }

        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.internal')) {
            throw WebsiteRefused::webhookAddressRefused('local');
        }

        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP) !== false
            && filter_var($literal, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw WebsiteRefused::webhookAddressRefused('local');
        }

        // What the name resolves to, not what it looks like: every address
        // must be public (P2 D3). A name that resolves somewhere private is
        // always refused. A name that does not resolve at all is refused too,
        // unless staff typing it by hand have said DNS is still going live
        // ($acceptUnresolved): delivery resolves it again before every attempt
        // and sends nothing until it does and every address is public.
        try {
            $this->guard->addressFor($literal);
        } catch (StorePlatformException $exception) {
            if (! $exception->retryable) {
                throw WebsiteRefused::webhookAddressRefused('private');
            }

            if (! $acceptUnresolved) {
                throw WebsiteRefused::webhookAddressRefused('unresolved');
            }
        }
    }

    protected function newSecret(): string
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * @param  array<string, mixed>  $after
     */
    protected function record(Website $website, User $actor, string $action, array $after): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $actor->id,
            auditableType: Website::class,
            auditableId: $website->id,
            after: $after,
            accountId: $website->business_account_id,
            module: 'website',
            isSensitive: PermissionAction::ManageIntegrations->isSensitive(),
        ));
    }
}
