<?php

namespace App\Domain\Website\Actions;

use App\Domain\Website\Api\WebhookSender;
use App\Domain\Website\Api\WebhookSignature;
use App\Domain\Website\Data\WebhookAnswer;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteWebhookEndpoint;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * A signed test sent to a store's webhook address (D85): does the store at
 * this address take Banij's updates?
 *
 * An event no storefront acts on (`connection.test`), with a fresh event id,
 * signed exactly like an update: the current secret first, and the previous
 * one if the store refuses that. Every storefront acknowledges an event it does
 * not know (contract §8.2). Passes only when the answer is a 2xx carrying the
 * storefront's JSON acknowledgement, so a hosting page that answers 200 does
 * not count.
 */
class TestWebhookEndpoint
{
    public const EVENT = 'connection.test';

    public function __construct(
        protected WebhookSender $sender,
    ) {}

    public function handle(WebsiteWebhookEndpoint $endpoint, ?string $url = null): WebhookAnswer
    {
        $endpoint->loadMissing('website');
        $timestamp = WebhookSender::timestamp();
        $eventId = (string) Str::ulid();
        $body = (string) json_encode([
            'event' => self::EVENT,
            'occurred_at' => CarbonImmutable::now()->toIso8601String(),
            'website_id' => $endpoint->website->public_id,
            'data' => ['test' => true],
        ]);
        $headers = [
            'Content-Type' => 'application/json',
            WebhookSignature::HEADER_EVENT => self::EVENT,
            WebhookSignature::HEADER_DELIVERY => $eventId,
            WebhookSignature::HEADER_TIMESTAMP => $timestamp,
        ];

        $answer = $this->sender->send($url ?? $endpoint->url, $endpoint->secret, $body, $headers, $timestamp);

        $previous = $endpoint->usablePreviousSecret();

        if ($answer->refusedSignature() && $previous !== null) {
            $answer = $this->sender->send($url ?? $endpoint->url, $previous, $body, $headers, $timestamp);
        }

        return $answer;
    }

    /**
     * Send the test and, when the store acknowledges it, take what the last
     * failures said back off the website: whatever needed a person has been
     * put right (an update, a new secret, a firewall rule). The updates that
     * waited are then sent at once by the recovery pass.
     */
    public function confirm(WebsiteWebhookEndpoint $endpoint): WebhookAnswer
    {
        $answer = $this->handle($endpoint);

        if (self::acknowledged($answer)) {
            Website::query()->whereKey($endpoint->website_id)->update([
                'connection_problem' => null, 'connection_problem_since' => null, 'connection_problem_detail' => null,
                'last_delivery_at' => CarbonImmutable::now(),
            ]);
        }

        return $answer;
    }

    /** Whether the answer is a storefront's own acknowledgement. */
    public static function acknowledged(WebhookAnswer $answer): bool
    {
        if (! $answer->landed()) {
            return false;
        }

        $body = json_decode((string) $answer->excerpt, true);

        return is_array($body) && is_string($body['status'] ?? null);
    }
}
