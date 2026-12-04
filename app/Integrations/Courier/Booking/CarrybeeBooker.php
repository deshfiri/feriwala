<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\Enums\CourierProviderCode;
use Illuminate\Http\Client\PendingRequest;

/**
 * Carrybee's merchant API. Three keys from its developer area go with every
 * request (Client-ID, Client-Secret, Client-Context). A parcel needs
 * Carrybee's own city and zone numbers: Carrybee reads them from the address
 * itself, and where it cannot, they are found by name in its lists.
 */
class CarrybeeBooker extends CourierApi
{
    public function code(): CourierProviderCode
    {
        return CourierProviderCode::Carrybee;
    }

    public function test(): void
    {
        $this->send(fn () => $this->signed()->get('/api/v2/stores'));
    }

    public function book(ParcelOrder $parcel): BookedParcel
    {
        [$city, $zone] = $this->place($parcel);

        $response = $this->send(fn () => $this->signed()->post('/api/v2/orders', array_filter([
            'store_id' => $this->key('store_id'),
            'merchant_order_id' => $parcel->invoice,
            'delivery_type' => 1,
            'product_type' => 1,
            'recipient_phone' => $parcel->recipientPhone,
            'recipient_name' => mb_substr($parcel->recipientName, 0, 100),
            'recipient_address' => mb_substr($parcel->recipientAddress, 0, 250),
            'city_id' => (int) $city,
            'zone_id' => (int) $zone,
            // Grams.
            'item_weight' => min(25000, (int) round($this->whole($parcel->weightKg) * 1000)),
            'item_quantity' => max(1, $parcel->itemCount),
            'product_description' => mb_substr($parcel->description, 0, 250),
            'special_instruction' => $parcel->note === null ? null : mb_substr($parcel->note, 0, 250),
            'collectable_amount' => (int) round((float) $parcel->codAmount->toDecimal()),
        ], static fn ($value) => $value !== null)), booking: true);

        $order = $response->json('data.order') ?? $response->json('data');
        $consignment = is_array($order) ? ($order['consignment_id'] ?? null) : null;

        if (! is_scalar($consignment) || trim((string) $consignment) === '') {
            throw new ParcelBookingFailed(ParcelBookingFailed::UNEXPECTED);
        }

        return new BookedParcel(
            consignmentId: (string) $consignment,
            // Carrybee tracks a parcel by its consignment id.
            trackingCode: (string) $consignment,
            status: null,
            charge: is_numeric($order['delivery_fee'] ?? null) ? (string) $order['delivery_fee'] : null,
        );
    }

    /**
     * @return array{0: int|string, 1: int|string}
     */
    protected function place(ParcelOrder $parcel): array
    {
        // Carrybee's own reading of the address first.
        try {
            $read = $this->send(fn () => $this->signed()->post('/api/v2/address-details', ['query' => $parcel->recipientAddress]))->json('data');

            if (is_array($read) && is_numeric($read['city_id'] ?? null) && is_numeric($read['zone_id'] ?? null)) {
                return [(int) $read['city_id'], (int) $read['zone_id']];
            }
        } catch (ParcelBookingFailed $failed) {
            if (in_array($failed->kind, [ParcelBookingFailed::CREDENTIALS, ParcelBookingFailed::NOT_CONFIGURED], true)) {
                throw $failed;
            }
        }

        $city = AreaMatcher::best($this->cities(), [$parcel->district, ...$parcel->areaNames]);
        $zone = $city === null ? null : AreaMatcher::best($this->zones((int) $city), $parcel->areaNames);

        if ($city === null || $zone === null) {
            throw $this->areaNotFound($parcel);
        }

        return [$city, $zone];
    }

    /**
     * @return array<int|string, string>
     */
    protected function cities(): array
    {
        return $this->remembered('cities', function (): array {
            $answer = $this->send(fn () => $this->signed()->get('/api/v2/cities'));

            return $this->pairs($answer->json('data.cities') ?? $answer->json('cities') ?? $answer->json('data'), 'id', 'name');
        });
    }

    /**
     * @return array<int|string, string>
     */
    protected function zones(int $city): array
    {
        return $this->remembered('zones:'.$city, function () use ($city): array {
            $answer = $this->send(fn () => $this->signed()->get('/api/v2/cities/'.$city.'/zones'));

            return $this->pairs($answer->json('data.zones') ?? $answer->json('zones') ?? $answer->json('data'), 'id', 'name');
        });
    }

    protected function signed(): PendingRequest
    {
        return $this->request()->withHeaders([
            'Client-ID' => $this->key('client_id'),
            'Client-Secret' => $this->key('client_secret'),
            'Client-Context' => $this->key('client_context'),
        ]);
    }
}
