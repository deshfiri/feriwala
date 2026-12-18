<?php

namespace App\Domain\Website\Api;

use App\Domain\Website\Actions\RepointWebhookEndpoint;
use App\Domain\Website\Data\WebhookAnswer;
use App\Integrations\Store\Exceptions\StorePlatformException;
use App\Integrations\Store\Support\OutboundAddressGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory as HttpFactory;
use Throwable;

/**
 * One signed POST to a store's webhook address (contract §7, D82): the one way
 * Banij sends to a store, for an update and for a connection test alike.
 *
 * The host is resolved and checked on every send, and the connection is
 * pinned to the address checked (P2 D3), so a name pointed inside Banij's
 * network since, or changed between the check and the request, reaches
 * nothing. Redirects are never followed: a store that moved says where to, and
 * that is kept so a person, or {@see RepointWebhookEndpoint},
 * can act on it.
 *
 * Says who is calling (`User-Agent`), so a partner's hosting can allow Banij by
 * name, and asks for JSON. Waits at most three seconds to connect and the
 * contract's ten in all.
 */
class WebhookSender
{
    public const USER_AGENT = 'Banij-Webhooks/1.0 (+https://hub.banij.co)';

    public function __construct(
        protected HttpFactory $http,
        protected OutboundAddressGuard $guard,
    ) {}

    /**
     * @param  array<string, string>  $headers  the event's own headers, without the signature
     */
    public function send(string $url, string $secret, string $body, array $headers, string $timestamp): WebhookAnswer
    {
        $pinned = $this->pin($url);

        if (! is_string($pinned)) {
            return WebhookAnswer::notSent($pinned === false ? WebhookAnswer::DNS_LOOKUP_FAILED : WebhookAnswer::ADDRESS_REFUSED);
        }

        $started = hrtime(true);

        try {
            $response = $this->http
                ->connectTimeout(3)
                ->timeout((int) config('website.webhooks.timeout_seconds', 10))
                ->withHeaders(WebhookSignature::withLegacyNames($headers + [
                    WebhookSignature::HEADER_SIGNATURE => WebhookSignature::sign($secret, $timestamp, $body),
                ]) + [
                    'User-Agent' => self::USER_AGENT,
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                // Never followed: a redirect is an answer, not a new address
                // to post signed data to (D3).
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => [$pinned]],
                ])
                ->post($url);

            $status = $response->status();
            $location = $status >= 300 && $status < 400 ? mb_substr(trim($response->header('Location')), 0, 500) : '';

            return new WebhookAnswer(
                status: $status,
                excerpt: self::clean($response->body()),
                error: null,
                location: $location === '' ? null : $location,
                durationMs: self::since($started),
            );
        } catch (Throwable $exception) {
            return new WebhookAnswer(null, null, self::clean($exception->getMessage()), null, self::since($started));
        }
    }

    /**
     * The URL's host pinned to an address checked just now, as a
     * `CURLOPT_RESOLVE` entry: null when it may not be called, false when its
     * name could not be looked up just now.
     */
    protected function pin(string $url): string|false|null
    {
        $parts = parse_url($url);
        $host = is_array($parts) ? trim((string) ($parts['host'] ?? ''), '[]') : '';

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || $host === '') {
            return null;
        }

        try {
            $address = $this->guard->addressFor($host);
        } catch (StorePlatformException $exception) {
            return $exception->retryable ? false : null;
        }

        $port = (int) ($parts['port'] ?? 443);

        return $host.':'.$port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);
    }

    /** At most 500 characters of valid UTF-8 with no NUL bytes, so the log row is always written. */
    protected static function clean(string $text): string
    {
        return mb_substr(str_replace("\0", '', mb_scrub($text, 'UTF-8')), 0, 500);
    }

    protected static function since(int|float $started): int
    {
        return (int) ((hrtime(true) - $started) / 1_000_000);
    }

    /** The current second, as the signature's timestamp. */
    public static function timestamp(): string
    {
        return (string) CarbonImmutable::now()->getTimestamp();
    }
}
