<?php

namespace App\Domain\Website\Actions;

use App\Domain\Billing\PaymentLogRedactor;
use App\Domain\Website\Api\WebhookSender;
use App\Domain\Website\Api\WebhookSignature;
use App\Domain\Website\Data\WebhookAnswer;
use App\Domain\Website\Enums\WebhookDeliveryState;
use App\Domain\Website\Enums\WebhookEvent;
use App\Domain\Website\Enums\WebsiteConnectionProblem;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\SyncQueueFailure;
use App\Domain\Website\Models\WebhookDelivery;
use App\Domain\Website\Models\WebhookLog;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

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
    public const NO_ENDPOINT = WebhookAnswer::NO_ENDPOINT;

    public const ADDRESS_REFUSED = WebhookAnswer::ADDRESS_REFUSED;

    /** While a store takes only the previous secret, the current one is tried again this often. */
    public const TRY_CURRENT_SECRET_EVERY_MINUTES = 60;

    /** The first attempt and the contract's eight retries (§7.3); the column's CHECK holds it. */
    public const LAST_ATTEMPT = 9;

    public function __construct(
        protected WebhookSender $sender,
        protected PaymentLogRedactor $redactor,
        protected RecomputeWebsiteConnectionHealth $health,
        protected RepointWebhookEndpoint $repoint,
    ) {}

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

            // A last attempt cut short (its worker stopped) is made again rather
            // than counted past the contract's nine (2026-12-18).
            $locked->forceFill([
                'attempt' => min($locked->attempt, self::LAST_ATTEMPT - 1) + 1,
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
        $timestamp = WebhookSender::timestamp();

        $headers = [
            'Content-Type' => 'application/json',
            WebhookSignature::HEADER_EVENT => $delivery->event_type->value,
            WebhookSignature::HEADER_DELIVERY => $delivery->event_id,
            WebhookSignature::HEADER_TIMESTAMP => $timestamp,
        ];

        if ($endpoint === null) {
            $answer = WebhookAnswer::notSent(self::NO_ENDPOINT);
            $this->log($delivery, '', $headers, $answer);
        } else {
            $answer = $this->sendSigned($delivery, $endpoint, $body, $headers, $timestamp);
        }

        $answer->landed()
            ? $this->delivered($delivery, (int) $answer->status)
            : $this->notDelivered($delivery, $answer->status, $answer->failure());

        $this->noteProblem($delivery, $answer);

        if ($endpoint !== null && $answer->location !== null) {
            $this->repoint->handle($endpoint, $answer->location);
        }

        $this->health->handle($delivery->website_id);
    }

    /**
     * Send, signed with the secret the store holds (D85).
     *
     * A store that refuses the signature is sent the same delivery again at
     * once, signed with the previous secret: Banij changed its secret and the
     * store did not. Which one the store takes is remembered, so it keeps
     * getting updates it can read, and the current one is tried again every
     * hour until the store takes it (a store on 1.5.0 or later fetches it by
     * itself). The store's own copy of the event id makes the second send
     * harmless if the first did land.
     *
     * @param  array<string, string>  $headers
     */
    protected function sendSigned(WebhookDelivery $delivery, WebsiteWebhookEndpoint $endpoint, string $body, array $headers, string $timestamp): WebhookAnswer
    {
        $now = CarbonImmutable::now();
        $previous = $endpoint->usablePreviousSecret();
        $onPrevious = $previous !== null && $endpoint->store_on_previous_secret_since !== null;
        $tryCurrent = ! $onPrevious
            || $endpoint->current_secret_tried_at === null
            || $endpoint->current_secret_tried_at->lessThanOrEqualTo($now->subMinutes(self::TRY_CURRENT_SECRET_EVERY_MINUTES));

        $order = $previous === null
            ? ['current' => $endpoint->secret]
            : ($tryCurrent ? ['current' => $endpoint->secret, 'previous' => $previous] : ['previous' => $previous, 'current' => $endpoint->secret]);

        if ($onPrevious && $tryCurrent) {
            $endpoint->forceFill(['current_secret_tried_at' => $now])->save();
        }

        $answer = WebhookAnswer::notSent(self::NO_ENDPOINT);

        foreach ($order as $which => $secret) {
            $answer = $this->sender->send($endpoint->url, $secret, $body, $headers, $timestamp);
            $this->log($delivery, $endpoint->url, $headers, $answer);

            if ($answer->landed()) {
                $endpoint->forceFill($which === 'previous'
                    // The current one was refused just now: tried again in an hour.
                    ? ['store_on_previous_secret_since' => $endpoint->store_on_previous_secret_since ?? $now, 'current_secret_tried_at' => $tryCurrent ? $now : $endpoint->current_secret_tried_at]
                    : ['store_on_previous_secret_since' => null])->save();

                break;
            }

            // The other secret only for a refused signature, or when the
            // hourly try of the current one fails some other way for a store
            // that takes the previous one.
            if (! $answer->refusedSignature() && ! ($which === 'current' && $onPrevious)) {
                break;
            }
        }

        return $answer;
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function log(WebhookDelivery $delivery, string $url, array $headers, WebhookAnswer $answer): void
    {
        WebhookLog::create([
            'webhook_delivery_id' => $delivery->id,
            'website_id' => $delivery->website_id,
            'attempt' => $delivery->attempt,
            'url' => $url,
            'response_status' => $answer->status,
            'duration_ms' => $answer->durationMs,

            // The signature header was never added to these, and the redactor
            // would remove it if it had been (§42).
            'request_headers' => $this->redactor->redact($headers),
            'response_excerpt' => $answer->excerpt,
            'error' => $answer->error,
            'response_location' => $answer->location,
            'created_at' => CarbonImmutable::now(),
        ]);
    }

    /**
     * What is wrong with the store's webhook, kept on the website until an
     * update lands again (D85). A store that cannot read its orders back is
     * clear only once news about an order lands.
     */
    protected function noteProblem(WebhookDelivery $delivery, WebhookAnswer $answer): void
    {
        if ($answer->landed()) {
            Website::query()
                ->whereKey($delivery->website_id)
                ->whereNotNull('connection_problem')
                ->when(! $delivery->event_type->concernsAnOrder(), fn ($query) => $query->where('connection_problem', '!=', WebsiteConnectionProblem::StoreReadBack->value))
                ->update(['connection_problem' => null, 'connection_problem_since' => null, 'connection_problem_detail' => null]);

            return;
        }

        $problem = WebsiteConnectionProblem::of($answer, $delivery->event_type);

        if ($problem === null) {
            return;
        }

        // A moment's timeout does not hide, or restart the clock of, what only
        // a person can put right.
        $known = WebsiteConnectionProblem::tryFrom((string) Website::query()->whereKey($delivery->website_id)->value('connection_problem'));

        if (! $problem->needsAPerson() && $known?->needsAPerson() === true) {
            return;
        }

        $detail = mb_substr($answer->location ?? trim((string) ($answer->excerpt ?? $answer->error)), 0, 300);

        // Since when this problem, not any problem: a new one starts its own clock.
        Website::query()
            ->whereKey($delivery->website_id)
            ->where(fn ($query) => $query->whereNull('connection_problem')->orWhere('connection_problem', '!=', $problem->value))
            ->update(['connection_problem_since' => CarbonImmutable::now()]);

        Website::query()->whereKey($delivery->website_id)->update([
            'connection_problem' => $problem->value,
            'connection_problem_detail' => $detail === '' ? null : $detail,
        ]);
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
            $error === WebhookAnswer::DNS_LOOKUP_FAILED => (string) __('website.integration.errors.dns_lookup'),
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
