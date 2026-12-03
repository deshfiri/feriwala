<?php

namespace App\Domain\Risk\Courier;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;

/**
 * BD Courier's documented API, with Banij's own key: one question answered with
 * every courier's counts, RedX and Carrybee among them, which publish no such
 * call of their own.
 *
 * Its terms allow asking about a new order waiting to be checked, by a person:
 * it is never asked in the background, and an answer is forgotten within thirty days.
 */
class BdCourierHistory implements CourierHistoryProvider
{
    public function __construct(
        protected CourierHistorySettings $settings,
        protected Factory $http,
    ) {}

    public function code(): string
    {
        return CourierHistorySettings::BDCOURIER;
    }

    public function isConfigured(): bool
    {
        return $this->settings->missing($this->code()) === [];
    }

    public function lookup(string $mobile): array
    {
        $key = $this->settings->secret($this->code(), 'api_key');

        if ($key === null) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::CREDENTIALS);
        }

        try {
            $response = $this->http
                ->withoutRedirecting()
                ->acceptJson()
                ->asJson()
                ->withToken($key)
                ->connectTimeout((int) config('fraud.connect_timeout', 5))
                ->timeout((int) config('fraud.timeout', 12))
                ->post((string) config('fraud.bdcourier.url'), ['phone' => $mobile]);
        } catch (ConnectionException) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::UNREACHABLE);
        }

        if (! $response->successful()) {
            throw CourierHistoryUnavailable::fromStatus($response->status());
        }

        $data = $response->json('data');

        if ($response->json('status') !== 'success' || ! is_array($data)) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::UNEXPECTED);
        }

        $records = [];

        foreach ($data as $courier => $figures) {
            if ($courier === 'summary' || ! is_array($figures) || ! is_string($courier) || preg_match('/^[a-z0-9_-]{2,24}$/i', $courier) !== 1) {
                continue;
            }

            if (! is_numeric($figures['total_parcel'] ?? null) || ! is_numeric($figures['success_parcel'] ?? null)) {
                continue;
            }

            $records[] = CourierRecord::counted(
                strtolower($courier),
                (int) $figures['total_parcel'],
                (int) $figures['success_parcel'],
                is_numeric($figures['cancelled_parcel'] ?? null) ? (int) $figures['cancelled_parcel'] : null,
            );
        }

        return $records;
    }
}
