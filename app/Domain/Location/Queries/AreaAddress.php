<?php

namespace App\Domain\Location\Queries;

use App\Domain\Location\Actions\ImportAddressAreas;
use App\Domain\Location\Models\AddressArea;

/**
 * Everything an address needs, from the one thing a person chooses: the area.
 *
 * People pick only District → Area and type the street. The division, the
 * postcode and the country come from the area, for the payment gateways, the
 * couriers, the labels and every order. The postcode is the area's own unless
 * the person corrected it (four digits); a wrong one is never kept.
 */
class AreaAddress
{
    public function __construct(protected AddressDirectory $directory) {}

    /**
     * Null when the id names no active area.
     *
     * @return array{area_id: string, area: string, district: string, division: string|null, postcode: string|null, postcode_suggested: string|null, postcodes: list<string>, country: string, country_code: string}|null
     */
    public function resolve(string $areaKey, ?string $postcode = null): ?array
    {
        $area = $this->directory->find($areaKey);

        return $area === null ? null : $this->of($area, $postcode);
    }

    /**
     * @return array{area_id: string, area: string, district: string, division: string|null, postcode: string|null, postcode_suggested: string|null, postcodes: list<string>, country: string, country_code: string}
     */
    public function of(AddressArea $area, ?string $postcode = null): array
    {
        $district = $area->addressDistrict;
        $postcode = is_string($postcode) && preg_match('/^\d{4}$/', trim($postcode)) === 1 ? trim($postcode) : null;

        return [
            'area_id' => $area->area_key,
            'area' => $area->name_en,
            'district' => $district->name_en ?? $area->district->name_en,
            'division' => $district?->division_en,
            'postcode' => $postcode ?? $area->postal_code,
            'postcode_suggested' => $area->postal_code,
            'postcodes' => $area->postcodes(),
            'country' => ImportAddressAreas::COUNTRY,
            'country_code' => ImportAddressAreas::COUNTRY_CODE,
        ];
    }

    /**
     * An address saved before, with what it lacks filled in from its area:
     * division, postcode, country and country code. What it already has is
     * kept. One with no area id is returned as it is.
     *
     * @param  array<string, mixed>  $address
     * @return array<string, mixed>
     */
    public function complete(array $address): array
    {
        $areaId = $address['area_id'] ?? null;
        $resolved = is_string($areaId) && $areaId !== '' ? $this->resolve($areaId) : null;

        if ($resolved === null) {
            return $address;
        }

        $blank = fn (string $key) => ! isset($address[$key]) || trim((string) (is_scalar($address[$key]) ? $address[$key] : '')) === '';

        foreach (['division' => 'division', 'postcode' => 'postcode', 'country' => 'country', 'country_code' => 'country_code'] as $key => $from) {
            if ($blank($key) && $resolved[$from] !== null) {
                $address[$key] = $resolved[$from];
            }
        }

        return $address;
    }
}
