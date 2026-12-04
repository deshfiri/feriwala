<?php

namespace App\Integrations\Courier\Booking;

use App\Domain\Courier\Enums\CourierProviderCode;
use Illuminate\Http\Client\PendingRequest;

/**
 * RedX's open API. One access token from the RedX merchant panel, sent as
 * `API-ACCESS-TOKEN: Bearer …`. A parcel needs RedX's own area number and
 * name: found by name among the district's areas, else by postcode.
 */
class RedxBooker extends CourierApi
{
    public function code(): CourierProviderCode
    {
        return CourierProviderCode::Redx;
    }

    public function test(): void
    {
        $this->send(fn () => $this->signed()->get('/pickup/stores'));
    }

    public function book(ParcelOrder $parcel): BookedParcel
    {
        [$areaId, $areaName] = $this->area($parcel);
        $store = $this->accounts->value('redx', 'pickup_store_id');

        $response = $this->send(fn () => $this->signed()->post('/parcel', array_filter([
            'customer_name' => mb_substr($parcel->recipientName, 0, 100),
            'customer_phone' => $parcel->recipientPhone,
            'delivery_area' => $areaName,
            'delivery_area_id' => (int) $areaId,
            'customer_address' => mb_substr($parcel->recipientAddress, 0, 250),
            'merchant_invoice_id' => $parcel->invoice,
            'cash_collection_amount' => (string) (int) round((float) $parcel->codAmount->toDecimal()),
            // Grams.
            'parcel_weight' => (int) round($this->whole($parcel->weightKg) * 1000),
            'instruction' => $parcel->note === null ? null : mb_substr($parcel->note, 0, 250),
            'value' => (int) round((float) $parcel->codAmount->toDecimal()),
            'pickup_store_id' => $store === null ? null : (int) $store,
        ], static fn ($value) => $value !== null)), booking: true);

        $tracking = $response->json('tracking_id');

        if (! is_scalar($tracking) || trim((string) $tracking) === '') {
            throw new ParcelBookingFailed(ParcelBookingFailed::UNEXPECTED);
        }

        // RedX has one number for a parcel: its tracking id.
        return new BookedParcel((string) $tracking, (string) $tracking, null, null);
    }

    /**
     * @return array{0: int|string, 1: string}
     */
    protected function area(ParcelOrder $parcel): array
    {
        foreach (array_filter(['district_name' => $parcel->district, 'post_code' => $parcel->postcode]) as $filter => $value) {
            $areas = $this->remembered($filter.':'.$value, fn () => $this->pairs(
                $this->send(fn () => $this->signed()->get('/areas', [$filter => $value]))->json('areas'),
                'id',
                'name',
            ));

            // By postcode, any area there will do; by district, only one named like the order's.
            $found = $filter === 'post_code' ? array_key_first($areas) : AreaMatcher::best($areas, $parcel->areaNames);

            if ($found !== null) {
                return [$found, $areas[$found]];
            }
        }

        throw $this->areaNotFound($parcel);
    }

    protected function signed(): PendingRequest
    {
        return $this->request()->withHeaders(['API-ACCESS-TOKEN' => 'Bearer '.$this->key('access_token')]);
    }
}
