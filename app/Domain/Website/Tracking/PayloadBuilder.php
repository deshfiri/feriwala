<?php

namespace App\Domain\Website\Tracking;

use App\Domain\Website\Models\WebsiteTrackingIntegration;

/**
 * An event, written the way each platform's server API officially takes it.
 *
 * - Google Analytics 4 Measurement Protocol: `client_id`, `events[{name,
 *   params}]`, GA4's e-commerce `items`, `user_data` hashed, `consent`.
 * - Meta Conversions API: `data[{event_name, event_time, event_id,
 *   action_source, event_source_url, user_data, custom_data}]`.
 * - TikTok Events API: `event_source: web`, `event_source_id` (the pixel),
 *   `data[{event, event_time, event_id, user, properties, page}]`.
 *
 * Tokens are not part of a payload; the sender adds them when it calls.
 */
final class PayloadBuilder
{
    /**
     * @return array<string, mixed>|null null when the platform has no such event
     */
    public static function for(WebsiteTrackingIntegration $integration, EventData $data, bool $test = false): ?array
    {
        $name = $data->event->nameOn($integration->platform);

        if ($name === null) {
            return null;
        }

        return match ($integration->platform) {
            TrackingPlatform::Google => self::google($name, $data),
            TrackingPlatform::Meta => self::meta($name, $data, $test ? $integration->setting('test_event_code') : ''),
            TrackingPlatform::TikTok => self::tiktok($name, $data, $integration->setting('pixel_id'), $test ? $integration->setting('test_event_code') : ''),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function google(string $name, EventData $data): array
    {
        $params = array_filter([
            'transaction_id' => $data->transactionId,
            'currency' => $data->event->carriesItems() ? $data->currency : null,
            'value' => WireNumber::of($data->value),
            'items' => $data->items === [] ? null : array_map(static fn (array $item) => array_filter([
                'item_id' => $item['id'],
                'item_name' => $item['name'],
                'item_brand' => $item['brand'] ?? null,
                'item_category' => $item['category'] ?? null,
                'item_variant' => $item['variant'] ?? null,
                'price' => WireNumber::of((string) $item['price']),
                'quantity' => $item['quantity'],
            ], static fn ($v) => $v !== null && $v !== ''), $data->items),
            // GA4 takes only a numeric session id.
            'session_id' => preg_match('/^\d+$/', (string) ($data->client['ga_session_id'] ?? '')) === 1 ? $data->client['ga_session_id'] : null,
            'engagement_time_msec' => 1,
            'page_location' => $data->pageUrl,
            ...$data->params,
        ], static fn ($v) => $v !== null && $v !== '');

        $userData = array_filter([
            'sha256_email_address' => isset($data->user['em_google']) || isset($data->user['em']) ? [$data->user['em_google'] ?? $data->user['em']] : null,
            'sha256_phone_number' => isset($data->user['ph_e164']) ? [$data->user['ph_e164']] : null,
        ]);

        return array_filter([
            // GA4 needs the browser's client id to join the visit; an order seen
            // without one gets a stable id of its own so it still counts.
            'client_id' => $data->client['ga_client_id'] ?? ('banij.'.substr(hash('sha256', $data->transactionId ?? $data->eventId), 0, 16)),
            'user_id' => $data->user['external_id'] ?? null,
            'timestamp_micros' => $data->eventTime * 1_000_000,
            'consent' => [
                'ad_user_data' => $data->consent['ad_user_data'] ? 'GRANTED' : 'DENIED',
                'ad_personalization' => $data->consent['ad_personalization'] ? 'GRANTED' : 'DENIED',
            ],
            'user_data' => $userData === [] || ! $data->adsAllowed() ? null : $userData,
            'events' => [['name' => $name, 'params' => $params]],
        ], static fn ($v) => $v !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function meta(string $name, EventData $data, string $testCode = ''): array
    {
        $userData = array_filter([
            'em' => isset($data->user['em']) ? [$data->user['em']] : null,
            'ph' => isset($data->user['ph']) ? [$data->user['ph']] : null,
            'fn' => isset($data->user['fn']) ? [$data->user['fn']] : null,
            'ln' => isset($data->user['ln']) ? [$data->user['ln']] : null,
            'ct' => isset($data->user['ct']) ? [$data->user['ct']] : null,
            'country' => isset($data->user['country']) ? [$data->user['country']] : null,
            'external_id' => isset($data->user['external_id']) ? [$data->user['external_id']] : null,
            // Meta wants these as they are, never hashed.
            'client_ip_address' => $data->client['ip'] ?? null,
            'client_user_agent' => $data->client['user_agent'] ?? null,
            'fbp' => $data->client['fbp'] ?? null,
            'fbc' => $data->client['fbc'] ?? null,
        ]);

        $customData = array_filter([
            'currency' => $data->event->carriesItems() ? $data->currency : null,
            'value' => WireNumber::of($data->value),
            'order_id' => $data->transactionId,
            'content_type' => $data->items === [] ? null : 'product',
            'content_ids' => $data->items === [] ? null : array_map(static fn (array $item) => $item['id'], $data->items),
            'contents' => $data->items === [] ? null : array_map(static fn (array $item) => [
                'id' => $item['id'],
                'quantity' => $item['quantity'],
                'item_price' => WireNumber::of((string) $item['price']),
            ], $data->items),
            // Meta reads num_items on InitiateCheckout only.
            'num_items' => $data->event === CommerceEvent::BeginCheckout ? array_sum(array_map(static fn (array $item) => $item['quantity'], $data->items)) : null,
            'search_string' => $data->params['search_term'] ?? null,
            'status' => $data->params['status'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        return array_filter([
            'data' => [array_filter([
                'event_name' => $name,
                'event_time' => $data->eventTime,
                'event_id' => $data->eventId,
                // A website event needs the browser's user agent; an order event
                // without one (no visit on record) is the system's own report.
                'action_source' => isset($data->client['user_agent']) ? 'website' : 'system_generated',
                'event_source_url' => $data->pageUrl,
                'user_data' => $userData,
                'custom_data' => $customData === [] ? null : $customData,
            ], static fn ($v) => $v !== null)],
            'test_event_code' => $testCode !== '' ? $testCode : null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function tiktok(string $name, EventData $data, string $pixelId, string $testCode = ''): array
    {
        $properties = array_filter([
            'currency' => $data->event->carriesItems() ? $data->currency : null,
            'value' => WireNumber::of($data->value),
            'order_id' => $data->transactionId,
            'content_type' => $data->items === [] ? null : 'product',
            'contents' => $data->items === [] ? null : array_map(static fn (array $item) => [
                'content_id' => $item['id'],
                'content_name' => $item['name'],
                'quantity' => $item['quantity'],
                'price' => WireNumber::of((string) $item['price']),
            ], $data->items),
            'query' => $data->params['search_term'] ?? null,
        ], static fn ($v) => $v !== null && $v !== '');

        return array_filter([
            'event_source' => 'web',
            'event_source_id' => $pixelId,
            'test_event_code' => $testCode !== '' ? $testCode : null,
            'data' => [array_filter([
                'event' => $name,
                'event_time' => $data->eventTime,
                'event_id' => $data->eventId,
                'user' => array_filter([
                    'email' => $data->user['em'] ?? null,
                    'phone' => $data->user['ph_e164'] ?? $data->user['ph'] ?? null,
                    'external_id' => $data->user['external_id'] ?? null,
                    'ttclid' => $data->client['ttclid'] ?? null,
                    'ttp' => $data->client['ttp'] ?? null,
                    'ip' => $data->client['ip'] ?? null,
                    'user_agent' => $data->client['user_agent'] ?? null,
                ]),
                'properties' => $properties === [] ? null : $properties,
                'page' => array_filter(['url' => $data->pageUrl, 'referrer' => $data->referrer]) ?: null,
            ], static fn ($v) => $v !== null)],
        ]);
    }
}
