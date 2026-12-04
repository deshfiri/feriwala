<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\CourierAccounts;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * What every courier API here shares: its fixed address (live or test), short
 * time limits, no redirects, and one reading of what went wrong.
 */
abstract class CourierApi implements ParcelBooker
{
    public function __construct(
        protected CourierAccounts $accounts,
        protected Factory $http,
        protected Cache $cache,
    ) {}

    protected function request(): PendingRequest
    {
        return $this->http
            ->baseUrl($this->accounts->baseUrl($this->code()->value))
            ->withoutRedirecting()
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) config('courier.api_connect_timeout', 5))
            ->timeout((int) config('courier.api_timeout', 25));
    }

    /** A saved key, or a refusal before anything is sent. */
    protected function key(string $field): string
    {
        return $this->accounts->value($this->code()->value, $field)
            ?? throw new ParcelBookingFailed(ParcelBookingFailed::NOT_CONFIGURED);
    }

    /**
     * @param  callable(): Response  $call
     * @param  bool  $booking  whether a parcel may come of it: then a lost answer is "unknown"
     */
    protected function send(callable $call, bool $booking = false): Response
    {
        try {
            $response = $call();
        } catch (ConnectionException $exception) {
            // Never connected: nothing reached the courier.
            $neverSent = preg_match('/could not resolve|connection refused|failed to connect|couldn\'t connect/i', $exception->getMessage()) === 1;

            throw new ParcelBookingFailed($booking && ! $neverSent ? ParcelBookingFailed::TIMEOUT : ParcelBookingFailed::UNREACHABLE);
        }

        if ($response->successful()) {
            return $response;
        }

        throw match (true) {
            in_array($response->status(), [401, 403], true) => new ParcelBookingFailed(ParcelBookingFailed::CREDENTIALS),
            $response->status() === 429 => new ParcelBookingFailed(ParcelBookingFailed::BUSY),
            $response->serverError() => new ParcelBookingFailed($booking ? ParcelBookingFailed::SERVER_ERROR : ParcelBookingFailed::BUSY),
            default => new ParcelBookingFailed(ParcelBookingFailed::REFUSED, $this->detail($response)),
        };
    }

    /** The courier's own short words about a refusal: its message and the first field it named. */
    protected function detail(Response $response): ?string
    {
        $parts = [];
        $message = $response->json('message');

        if (is_string($message)) {
            $parts[] = $message;
        }

        $errors = $response->json('errors') ?? $response->json('validation_errors');

        if (is_array($errors)) {
            foreach ($errors as $field => $messages) {
                $first = is_array($messages) ? reset($messages) : $messages;

                if (is_string($first)) {
                    $parts[] = (is_string($field) ? $field.': ' : '').$first;
                    break;
                }
            }
        }

        $text = trim(strip_tags(implode(' — ', array_unique($parts))));

        return $text === '' ? null : mb_substr($text, 0, 200);
    }

    /**
     * A list that rarely changes (cities, zones, areas), kept a day.
     *
     * @param  callable(): array<int|string, string>  $load
     * @return array<int|string, string>
     */
    protected function remembered(string $name, callable $load): array
    {
        $key = 'courier-areas:'.$this->code()->value.':'.($this->accounts->sandbox($this->code()->value) ? 'sandbox' : 'live').':'.$name;
        $kept = $this->cache->get($key);

        if (is_array($kept)) {
            return $kept;
        }

        $list = $load();

        if ($list !== []) {
            $this->cache->put($key, $list, now()->addHours((int) config('courier.area_list_hours', 24)));
        }

        return $list;
    }

    /**
     * The list in an answer, as number => name, whatever wrapper it came in.
     *
     * @return array<int|string, string>
     */
    protected function pairs(mixed $items, string $id, string $name): array
    {
        $pairs = [];

        foreach (is_array($items) ? $items : [] as $item) {
            if (is_array($item) && isset($item[$id], $item[$name]) && (is_int($item[$id]) || is_string($item[$id])) && is_string($item[$name])) {
                $pairs[$item[$id]] = $item[$name];
            }
        }

        return $pairs;
    }

    protected function areaNotFound(ParcelOrder $parcel): ParcelBookingFailed
    {
        return new ParcelBookingFailed(ParcelBookingFailed::AREA_NOT_FOUND, trim(implode(', ', array_filter([$parcel->areaNames[0] ?? null, $parcel->district]))) ?: null);
    }

    protected function whole(float $weightKg): float
    {
        return max(0.5, round($weightKg, 2));
    }
}
