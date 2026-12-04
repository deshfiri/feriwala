<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\Enums\CourierProviderCode;

/**
 * Pathao Courier's merchant API ("Aladdin").
 *
 * Signing in (client id and secret, plus the merchant login) gives a token,
 * kept encrypted in the cache until shortly before it ends. A parcel needs
 * Pathao's own city and zone numbers: they are found by name in Pathao's
 * lists, kept a day.
 */
class PathaoBooker extends CourierApi
{
    public function code(): CourierProviderCode
    {
        return CourierProviderCode::Pathao;
    }

    public function test(): void
    {
        $this->signedIn(fn (string $token) => $this->send(fn () => $this->request()->withToken($token)->get('/aladdin/api/v1/stores')));
    }

    public function book(ParcelOrder $parcel): BookedParcel
    {
        return $this->signedIn(fn (string $token) => $this->bookWith($token, $parcel));
    }

    protected function bookWith(string $token, ParcelOrder $parcel): BookedParcel
    {
        $city = AreaMatcher::best($this->cities($token), [$parcel->district, ...$parcel->areaNames]);

        if ($city === null) {
            throw $this->areaNotFound($parcel);
        }

        $zone = AreaMatcher::best($this->zones($token, (int) $city), $parcel->areaNames);

        if ($zone === null) {
            throw $this->areaNotFound($parcel);
        }

        $response = $this->send(fn () => $this->request()->withToken($token)->post('/aladdin/api/v1/orders', [
            'store_id' => (int) $this->key('store_id'),
            'merchant_order_id' => $parcel->invoice,
            'recipient_name' => mb_substr($parcel->recipientName, 0, 100),
            'recipient_phone' => $parcel->recipientPhone,
            'recipient_address' => mb_substr($parcel->recipientAddress, 0, 220),
            'recipient_city' => (int) $city,
            'recipient_zone' => (int) $zone,
            'delivery_type' => 48,
            'item_type' => 2,
            'special_instruction' => $parcel->note === null ? null : mb_substr($parcel->note, 0, 250),
            'item_quantity' => max(1, $parcel->itemCount),
            'item_weight' => $this->whole($parcel->weightKg),
            'amount_to_collect' => (int) round((float) $parcel->codAmount->toDecimal()),
            'item_description' => mb_substr($parcel->description, 0, 250),
        ]), booking: true);

        $data = $response->json('data');
        $consignment = is_array($data) ? ($data['consignment_id'] ?? null) : null;

        if (! is_scalar($consignment) || trim((string) $consignment) === '') {
            throw new ParcelBookingFailed(ParcelBookingFailed::UNEXPECTED);
        }

        return new BookedParcel(
            consignmentId: (string) $consignment,
            // Pathao tracks a parcel by its consignment id.
            trackingCode: (string) $consignment,
            status: is_string($data['order_status'] ?? null) ? $data['order_status'] : null,
            charge: is_numeric($data['delivery_fee'] ?? null) ? (string) $data['delivery_fee'] : null,
        );
    }

    /**
     * @return array<int|string, string>
     */
    protected function cities(string $token): array
    {
        return $this->remembered('cities', fn () => $this->pairs(
            $this->send(fn () => $this->request()->withToken($token)->get('/aladdin/api/v1/city-list'))->json('data.data'),
            'city_id',
            'city_name',
        ));
    }

    /**
     * @return array<int|string, string>
     */
    protected function zones(string $token, int $city): array
    {
        return $this->remembered('zones:'.$city, fn () => $this->pairs(
            $this->send(fn () => $this->request()->withToken($token)->get('/aladdin/api/v1/cities/'.$city.'/zone-list'))->json('data.data'),
            'zone_id',
            'zone_name',
        ));
    }

    public function forgetToken(): void
    {
        $this->cache->forget($this->tokenKey());
    }

    /**
     * Runs with a token. A kept token Pathao no longer takes is dropped and the
     * call made once more with a new one: a refused sign-in books nothing.
     *
     * @template T
     *
     * @param  callable(string): T  $call
     * @return T
     */
    protected function signedIn(callable $call): mixed
    {
        $wasKept = $this->cache->has($this->tokenKey());

        try {
            return $call($this->token());
        } catch (ParcelBookingFailed $failed) {
            if (! $wasKept || $failed->kind !== ParcelBookingFailed::CREDENTIALS) {
                throw $failed;
            }

            $this->forgetToken();

            return $call($this->token());
        }
    }

    protected function token(): string
    {
        $kept = $this->cache->get($this->tokenKey());

        if (is_string($kept)) {
            return (string) decrypt($kept);
        }

        $details = [
            'client_id' => $this->key('client_id'),
            'client_secret' => $this->key('client_secret'),
            'username' => $this->key('username'),
            'password' => $this->key('password'),
            'grant_type' => 'password',
        ];

        try {
            $response = $this->send(fn () => $this->request()->post('/aladdin/api/v1/issue-token', $details));
        } catch (ParcelBookingFailed $failed) {
            // Pathao answers a wrong login with 400 or 422.
            throw $failed->kind === ParcelBookingFailed::REFUSED ? new ParcelBookingFailed(ParcelBookingFailed::CREDENTIALS) : $failed;
        }

        $token = $response->json('access_token');

        if (! is_string($token) || $token === '') {
            throw new ParcelBookingFailed(ParcelBookingFailed::CREDENTIALS);
        }

        $seconds = is_numeric($response->json('expires_in')) ? (int) $response->json('expires_in') : 3600;
        $this->cache->put($this->tokenKey(), encrypt($token), max(60, min($seconds - 300, 86400)));

        return $token;
    }

    protected function tokenKey(): string
    {
        return 'courier:pathao-token:'.($this->accounts->sandbox('pathao') ? 'sandbox' : 'live');
    }
}
