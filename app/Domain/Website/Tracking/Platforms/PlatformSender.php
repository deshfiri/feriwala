<?php

namespace App\Domain\Website\Tracking\Platforms;

use App\Domain\Website\Models\WebsiteTrackingIntegration;
use App\Domain\Website\Tracking\TrackingPlatform;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Calls one platform's server API for one website, with that website's own
 * credentials and nobody else's. Secrets are read from the integration at the
 * moment of the call and never written into the stored payload or a log line.
 */
final class PlatformSender
{
    public function __construct(protected Http $http) {}

    /**
     * Send one stored payload.
     *
     * @param  array<string, mixed>  $payload
     */
    public function send(WebsiteTrackingIntegration $integration, array $payload, bool $validateOnly = false): SendResult
    {
        try {
            return match ($integration->platform) {
                TrackingPlatform::Google => $this->google($integration, $payload, $validateOnly),
                TrackingPlatform::Meta => $this->meta($integration, $payload),
                TrackingPlatform::TikTok => $this->tiktok($integration, $payload),
            };
        } catch (ConnectionException $exception) {
            return SendResult::unavailable(0, $this->redact($integration, 'Could not reach '.$integration->platform->label().': '.$exception->getMessage()));
        }
    }

    /**
     * Whether the credentials are accepted, without recording anything on the
     * platform: GA4's validation endpoint, Meta's pixel lookup with the token,
     * and TikTok's own test-event path (a test event code is required there).
     */
    public function check(WebsiteTrackingIntegration $integration): SendResult
    {
        try {
            return match ($integration->platform) {
                TrackingPlatform::Google => $this->google($integration, [
                    'client_id' => 'banij.connection-check',
                    'events' => [['name' => 'banij_connection_check', 'params' => ['engagement_time_msec' => 1]]],
                ], true),
                TrackingPlatform::Meta => $this->metaPixel($integration),
                TrackingPlatform::TikTok => $integration->setting('test_event_code') === ''
                    ? SendResult::refused(422, 'Add a TikTok test event code to check the connection without recording a real event.')
                    : $this->tiktok($integration, [
                        'event_source' => 'web',
                        'event_source_id' => $integration->setting('pixel_id'),
                        'test_event_code' => $integration->setting('test_event_code'),
                        'data' => [['event' => 'ViewContent', 'event_time' => time(), 'event_id' => 'banij-check-'.bin2hex(random_bytes(6))]],
                    ]),
            };
        } catch (ConnectionException $exception) {
            return SendResult::unavailable(0, $this->redact($integration, 'Could not reach '.$integration->platform->label().': '.$exception->getMessage()));
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function google(WebsiteTrackingIntegration $integration, array $payload, bool $validateOnly): SendResult
    {
        $url = (string) config($validateOnly ? 'website.tracking.ga4_debug_endpoint' : 'website.tracking.ga4_endpoint');

        $response = $this->client()->post($url.'?'.http_build_query([
            'measurement_id' => $integration->setting('ga4_measurement_id'),
            'api_secret' => $integration->secret('ga4_api_secret'),
        ]), $payload);

        if (! $validateOnly) {
            // The collect endpoint answers 2xx for anything it received; it does not validate.
            return $response->successful() ? SendResult::accepted($response->status()) : SendResult::fromStatus($response->status(), $this->error($response));
        }

        $messages = (array) ($response->json('validationMessages') ?? []);

        if (! $response->successful()) {
            return SendResult::fromStatus($response->status(), $this->error($response));
        }

        return $messages === []
            ? SendResult::accepted($response->status())
            : SendResult::refused(422, (string) (($messages[0]['description'] ?? null) ?: 'GA4 did not accept the event.'));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function meta(WebsiteTrackingIntegration $integration, array $payload): SendResult
    {
        $response = $this->client()->post($this->metaUrl($integration->setting('pixel_id').'/events'), [
            ...$payload,
            'access_token' => $integration->secret('capi_access_token'),
        ]);

        if ($response->successful() && (int) $response->json('events_received', 0) > 0) {
            return SendResult::accepted($response->status());
        }

        return SendResult::fromStatus($response->successful() ? 422 : $response->status(), $this->error($response));
    }

    protected function metaPixel(WebsiteTrackingIntegration $integration): SendResult
    {
        $response = $this->client()->get($this->metaUrl($integration->setting('pixel_id')), [
            'fields' => 'id,name',
            'access_token' => $integration->secret('capi_access_token'),
        ]);

        return $response->successful() && (string) $response->json('id') === $integration->setting('pixel_id')
            ? SendResult::accepted($response->status())
            : SendResult::fromStatus($response->successful() ? 422 : $response->status(), $this->error($response));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    protected function tiktok(WebsiteTrackingIntegration $integration, array $payload): SendResult
    {
        $response = $this->client()
            ->withHeaders(['Access-Token' => $integration->secret('events_api_access_token')])
            ->post((string) config('website.tracking.tiktok_endpoint'), $payload);

        // TikTok answers 200 with its own `code`: 0 is success.
        if ($response->successful() && (int) $response->json('code', -1) === 0) {
            return SendResult::accepted($response->status());
        }

        $code = (int) $response->json('code', 0);
        $status = $response->successful() ? ($code === 40100 || $code === 51001 ? 429 : 422) : $response->status();

        return SendResult::fromStatus($status, $this->error($response));
    }

    /** Any secret of this integration taken out of a message (a cURL error quotes the URL). */
    protected function redact(WebsiteTrackingIntegration $integration, string $message): string
    {
        foreach (array_filter($integration->credentials ?? []) as $secret) {
            $message = str_replace((string) $secret, '[redacted]', $message);
        }

        return $message;
    }

    protected function metaUrl(string $path): string
    {
        return rtrim((string) config('website.tracking.meta_graph_url'), '/').'/'.config('website.tracking.meta_graph_version').'/'.$path;
    }

    protected function client(): PendingRequest
    {
        return $this->http->acceptJson()->asJson()->timeout((int) config('website.tracking.timeout_seconds', 10));
    }

    /** What went wrong, from the platform's own answer, never echoing a secret. */
    protected function error(Response $response): string
    {
        $message = $response->json('error.message')
            ?? $response->json('message')
            ?? $response->json('validationMessages.0.description')
            ?? mb_substr($response->body(), 0, 300);

        return 'HTTP '.$response->status().': '.(is_string($message) && $message !== '' ? $message : 'no detail');
    }
}
