<?php

namespace App\Domain\Website\Actions;

use App\Domain\Billing\PaymentLogRedactor;
use App\Domain\Website\Api\WebhookSignature;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\WebhookLog;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use App\Integrations\Store\Exceptions\StorePlatformException;
use App\Integrations\Store\Support\OutboundAddressGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * One attempt at one delivery, and everything that follows from it
 * (contract §7.3, §7.4, §17.3, P5-20, P5-22, P5-26–P5-28).
 *
 * Sends the event signed with the endpoint's current secret, with the headers
 * the contract lists and a ten-second timeout, then writes down what happened:
 *
 *   - **delivered** on any 2xx — the product it was about is marked synchronised
 *     and the website's last synchronisation moves;
 *   - **retrying** otherwise, with the next attempt due after the contract's
 *     backoff, picked up by the scheduler;
 *   - **failed** once the retries are spent — the dead-letter state — with a
 *     row in the failed-sync queue for a person and the product marked failed.
 *
 * Every attempt is logged with its headers redacted, and the website's
 * connection health is worked out again ({@see RecomputeWebsiteConnectionHealth}).
 *
 * Re-reads the delivery under a row lock and does nothing to one that is
 * already finished, so a duplicate job — a retry dispatched twice — sends
 * nothing twice.
 */
class AttemptWebhookDelivery
{
    public const NO_ENDPOINT = 'No active webhook endpoint.';

    public const ADDRESS_REFUSED = 'The webhook address does not resolve to a public address.';

    public function __construct(
        protected HttpFactory $http,
        protected PaymentLogRedactor $redactor,
        protected OutboundAddressGuard $guard,
        protected RecomputeWebsiteConnectionHealth $health,
    ) {}

    /**
     * The endpoint's host pinned to an address checked just now, as a
     * `CURLOPT_RESOLVE` entry, or null when it may not be called (P2 D3).
     *
     * Resolved on every attempt, retries included, so an endpoint whose name
     * has since been pointed inside the platform's network is refused; and the
     * connection goes to exactly the address that was checked, so a DNS answer
     * that changes between the check and the request (rebinding) cannot reach
     * anywhere else.
     */
    protected function pin(string $url): ?string
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || $host === '') {
            return null;
        }

        try {
            $address = $this->guard->addressFor($host);
        } catch (StorePlatformException) {
            return null;
        }

        $port = (int) ($parts['port'] ?? 443);

        return $host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);
    }

    public function handle(int $deliveryId): void
    {
        $delivery = DB::transaction(function () use ($deliveryId) {
            /** @var WebhookDelivery|null $locked */
            $locked = WebhookDelivery::query()->lockForUpdate()->find($deliveryId);

            if ($locked === null || $locked->state->isFinished()) {
                return null;
            }

            if ($locked->state === WebhookDeliveryState::Retrying
                && $locked->next_retry_at !== null
                && $locked->next_retry_at->isFuture()) {
                return null;
            }

            $locked->forceFill([
                'attempt' => $locked->attempt + 1,
                'dispatched_at' => CarbonImmutable::now(),
            ])->save();

            return $locked;
        });

        if (! $delivery instanceof WebhookDelivery) {
            return;
        }

        /** @var WebsiteWebhookEndpoint|null $endpoint */
        $endpoint = WebsiteWebhookEndpoint::query()
            ->where('website_id', $delivery->website_id)
            ->where('is_active', true)
            ->first();

        $body = (string) json_encode($delivery->payload);
        $timestamp = (string) CarbonImmutable::now()->getTimestamp();
        $started = hrtime(true);
        $status = null;
        $excerpt = null;
        $error = null;

        $headers = [
            'Content-Type' => 'application/json',
            WebhookSignature::HEADER_EVENT => $delivery->event_type->value,
            WebhookSignature::HEADER_DELIVERY => $delivery->event_id,
            WebhookSignature::HEADER_TIMESTAMP => $timestamp,
        ];

        if ($endpoint === null) {
            $error = self::NO_ENDPOINT;
        } elseif (($pinned = $this->pin($endpoint->url)) === null) {
            $error = self::ADDRESS_REFUSED;
        } else {
            try {
                $response = $this->http
                    ->timeout((int) config('website.webhooks.timeout_seconds', 10))
                    ->withHeaders(WebhookSignature::withLegacyNames($headers + [
                        WebhookSignature::HEADER_SIGNATURE => WebhookSignature::sign($endpoint->secret, $timestamp, $body),
                    ]))
                    ->withBody($body, 'application/json')
                    // Never followed: a redirect is an answer, not a new
                    // address to post signed data to (D3).
                    ->withOptions([
                        'allow_redirects' => false,
                        'curl' => [CURLOPT_RESOLVE => [$pinned]],
                    ])
                    ->post($endpoint->url);

                $status = $response->status();
                $excerpt = mb_substr($response->body(), 0, 500);
            } catch (Throwable $exception) {
                $error = mb_substr($exception->getMessage(), 0, 500);
            }
        }

        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);

        WebhookLog::create([
            'webhook_delivery_id' => $delivery->id,
            'website_id' => $delivery->website_id,
            'attempt' => $delivery->attempt,
            'url' => $endpoint === null ? '' : $endpoint->url,
            'response_status' => $status,
            'duration_ms' => $durationMs,

            // The signature header was never added to these, and the redactor
            // would remove it if it had been (§42).
            'request_headers' => $this->redactor->redact($headers),
            'response_excerpt' => $excerpt,
            'error' => $error,
            'created_at' => CarbonImmutable::now(),
        ]);

        $succeeded = $status !== null && $status >= 200 && $status < 300;

        $succeeded
            ? $this->delivered($delivery, $status)
            : $this->notDelivered($delivery, $status, $error ?? 'The storefront answered '.$status.'.');

        $this->health->handle($delivery->website_id);
    }

    /**
     * Why a delivery did not land, as the partner reads it.
     *
     * The recorded error is the transport's own message — which host, which
     * proxy, which address it tried — and stays in the webhook log for support.
     * The partner is told what happened in their language, and nothing about
     * the platform's network.
     */
    public static function describe(?int $status, ?string $error): ?string
    {
        return match (true) {
            $status !== null && ($status < 200 || $status >= 300) => (string) __('website.integration.errors.answered', ['status' => $status]),
            $error === null => null,
            $error === self::NO_ENDPOINT => (string) __('website.integration.errors.no_endpoint'),
            $error === self::ADDRESS_REFUSED => (string) __('website.integration.errors.address_refused'),
            str_contains($error, 'cURL error 28') || stripos($error, 'timed out') !== false => (string) __('website.integration.errors.timed_out'),
            default => (string) __('website.integration.errors.unreachable'),
        };
    }

    protected function delivered(WebhookDelivery $delivery, int $status): void
    {
        $now = CarbonImmutable::now();

        $delivery->forceFill([
            'state' => WebhookDeliveryState::Delivered,
            'response_status' => $status,
            'responded_at' => $now,
            'delivered_at' => $now,
            'next_retry_at' => null,
            'last_error' => null,
        ])->save();

        Website::query()->whereKey($delivery->website_id)->update([
            'webhook_connected_at' => DB::raw('COALESCE(webhook_connected_at, NOW())'),
            'last_synced_at' => $now,
            'last_delivery_at' => $now,
        ]);

        if ($delivery->event_type->concernsProduct() && $delivery->subject_type === 'website_product') {
            // One deleted since is told about too: its last event took it off sale.
            WebsiteProduct::withTrashed()
                ->whereKey($delivery->subject_id)
                // Only a copy that has not changed again since this was queued,
                // and without touching `updated_at`, which is the content's.
                ->where('updated_at', '<=', $delivery->updated_at)
                ->toBase()
                ->update([
                    'sync_status' => WebsiteSyncStatus::Synced->value,
                    'last_synced_at' => $now,
                    'sync_error' => null,
                ]);
        }

        SyncQueueFailure::query()
            ->where('webhook_delivery_id', $delivery->id)
            ->unresolved()
            ->update(['resolved_at' => $now]);

        // Something newer about the same order, payment or product has
        // landed: the older ones given up on are behind it, and are never
        // sent again over it (2026-12-18).
        if ($delivery->subject_type !== null && $delivery->subject_id !== null) {
            SyncQueueFailure::query()
                ->where('website_id', $delivery->website_id)
                ->unresolved()
                ->whereIn('webhook_delivery_id', WebhookDelivery::query()
                    ->where('website_id', $delivery->website_id)
                    ->where('subject_type', $delivery->subject_type)
                    ->where('subject_id', $delivery->subject_id)
                    ->where('id', '<', $delivery->id)
                    ->select('id'))
                ->update(['resolved_at' => $now]);
        }

        if ($delivery->event_type === WebhookEvent::WebsiteUpdated) {
            $this->refreshed($delivery->website_id, $now);
        }
    }

    /**
     * The storefront was told to read everything again, and took it (2026-12-18).
     *
     * On a website event it drops every page, product and stock figure it has
     * cached and reads them from the API, so whatever an earlier delivery failed
     * to tell it about a product, its stock or a category, it now has. Those
     * failures are put right, and the products marked as failed are synchronised.
     * Orders, payments and the rest are not: a refresh carries nothing about them.
     */
    protected function refreshed(int $websiteId, CarbonImmutable $now): void
    {
        $catalogue = array_values(array_map(
            fn (WebhookEvent $event): string => $event->value,
            array_filter(WebhookEvent::cases(), fn (WebhookEvent $event): bool => $event->refreshedByTheWebsite()),
        ));

        SyncQueueFailure::query()
            ->where('website_id', $websiteId)
            ->unresolved()
            ->where('failed_at', '<=', $now)
            ->whereIn('webhook_delivery_id', WebhookDelivery::query()
                ->where('website_id', $websiteId)
                ->whereIn('event_type', $catalogue)
                ->select('id'))
            ->update(['resolved_at' => $now]);

        WebsiteProduct::withTrashed()
            ->where('website_id', $websiteId)
            ->where('sync_status', WebsiteSyncStatus::Failed->value)
            ->where('updated_at', '<=', $now)
            ->toBase()
            ->update([
                'sync_status' => WebsiteSyncStatus::Synced->value,
                'last_synced_at' => $now,
                'sync_error' => null,
            ]);
    }

    protected function notDelivered(WebhookDelivery $delivery, ?int $status, string $error): void
    {
        $now = CarbonImmutable::now();

        /** @var array<int, int> $backoff */
        $backoff = config('website.webhooks.backoff', [10, 30, 120, 600, 1800, 7200, 21600, 43200]);

        // attempt 1 failed → wait backoff[0] before attempt 2, and so on; once
        // every delay has been used the delivery is failed (contract §7.3).
        $delay = $backoff[$delivery->attempt - 1] ?? null;

        if ($delay !== null) {
            $delivery->forceFill([
                'state' => WebhookDeliveryState::Retrying,
                'response_status' => $status,
                'responded_at' => $status === null ? null : $now,
                'last_error' => $error,
                'next_retry_at' => $now->addSeconds($delay),
            ])->save();

            return;
        }

        $delivery->forceFill([
            'state' => WebhookDeliveryState::Failed,
            'response_status' => $status,
            'responded_at' => $status === null ? null : $now,
            'last_error' => $error,
            'next_retry_at' => null,
        ])->save();

        /** @var SyncQueueFailure|null $existing */
        $existing = SyncQueueFailure::query()
            ->where('webhook_delivery_id', $delivery->id)
            ->unresolved()
            ->first();

        $existing === null
            ? SyncQueueFailure::create([
                'website_id' => $delivery->website_id,
                'kind' => SyncQueueFailure::KIND_WEBHOOK,
                'webhook_delivery_id' => $delivery->id,
                'error' => $error,
                'attempts' => $delivery->attempt,
                'failed_at' => $now,
            ])
            : $existing->forceFill(['error' => $error, 'attempts' => $delivery->attempt, 'failed_at' => $now])->save();

        if ($delivery->event_type->concernsProduct() && $delivery->subject_type === 'website_product') {
            WebsiteProduct::withTrashed()->whereKey($delivery->subject_id)->toBase()->update([
                'sync_status' => WebsiteSyncStatus::Failed->value,
                'sync_error' => mb_substr($error, 0, 500),
            ]);
        }
    }
}
