<?php

namespace App\Domain\Risk\Courier;

use App\Domain\Courier\CourierAccounts;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * Pathao Courier's word on a customer, with Banij's own merchant account: the
 * same Pathao keys parcels are booked with (Settings → Couriers).
 *
 * Signing in gives a token good for a while, kept encrypted in the cache. Some
 * accounts are given counts, some only a word; the word is shown as it came and
 * no count is made up from it.
 */
class PathaoHistory implements CourierHistoryProvider
{
    protected const TOKEN_KEY = 'fraud:pathao-token';

    /** The merchant login the check signs in with; the store number is not needed. */
    protected const LOGIN = ['client_id', 'client_secret', 'username', 'password'];

    public function __construct(
        protected CourierAccounts $accounts,
        protected Factory $http,
        protected Cache $cache,
    ) {}

    public function code(): string
    {
        return CourierHistorySettings::PATHAO;
    }

    public function isConfigured(): bool
    {
        foreach (self::LOGIN as $field) {
            if ($this->accounts->value('pathao', $field) === null) {
                return false;
            }
        }

        return true;
    }

    public function forgetToken(): void
    {
        $this->cache->forget(self::TOKEN_KEY);
    }

    public function lookup(string $mobile): array
    {
        $response = $this->ask($mobile, $this->token());

        // The token ended early: sign in once more, and only once.
        if ($response->status() === 401) {
            $this->forgetToken();
            $response = $this->ask($mobile, $this->token());
        }

        if (! $response->successful()) {
            throw CourierHistoryUnavailable::fromStatus($response->status());
        }

        $data = $response->json('data');

        if (! is_array($data)) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::UNEXPECTED);
        }

        $customer = is_array($data['customer'] ?? null) ? $data['customer'] : [];
        $rating = is_string($data['customer_rating'] ?? null) && preg_match('/^[a-z_]{1,40}$/', $data['customer_rating']) === 1
            ? $data['customer_rating']
            : null;

        if (is_numeric($customer['total_delivery'] ?? null) && is_numeric($customer['successful_delivery'] ?? null)) {
            return [CourierRecord::counted('pathao', (int) $customer['total_delivery'], (int) $customer['successful_delivery'], rating: $rating)];
        }

        return [new CourierRecord(courier: 'pathao', rating: $rating)];
    }

    protected function ask(string $mobile, string $token): Response
    {
        return $this->send(fn () => $this->request()
            ->withToken($token)
            ->post((string) config('fraud.pathao.history_url'), ['phone' => $mobile]));
    }

    /**
     * @throws CourierHistoryUnavailable
     */
    protected function token(): string
    {
        $kept = $this->cache->get(self::TOKEN_KEY);

        if (is_string($kept)) {
            return (string) decrypt($kept);
        }

        if (! $this->isConfigured()) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::CREDENTIALS);
        }

        $secret = fn (string $field) => $this->accounts->value('pathao', $field);
        $response = $this->send(fn () => $this->request()->post((string) config('fraud.pathao.token_url'), [
            'client_id' => $secret('client_id'),
            'client_secret' => $secret('client_secret'),
            'username' => $secret('username'),
            'password' => $secret('password'),
            'grant_type' => 'password',
        ]));

        // A refused sign-in is answered as any 4xx.
        if ($response->clientError() && $response->status() !== 429) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::CREDENTIALS);
        }

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw CourierHistoryUnavailable::fromStatus($response->status());
        }

        $seconds = is_numeric($response->json('expires_in')) ? (int) $response->json('expires_in') : 3600;
        $this->cache->put(self::TOKEN_KEY, encrypt($token), max(60, min($seconds - 300, 86400)));

        return $token;
    }

    /**
     * @param  callable(): Response  $call
     */
    protected function send(callable $call): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new CourierHistoryUnavailable(CourierHistoryUnavailable::UNREACHABLE);
        }
    }

    protected function request(): PendingRequest
    {
        return $this->http
            ->withoutRedirecting()
            ->acceptJson()
            ->asJson()
            ->connectTimeout((int) config('fraud.connect_timeout', 5))
            ->timeout((int) config('fraud.timeout', 12));
    }
}
