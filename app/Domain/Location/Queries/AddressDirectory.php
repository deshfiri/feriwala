<?php

namespace App\Domain\Location\Queries;

use App\Domain\Billing\Enums\DeliveryArea;
use App\Domain\Location\Models\AddressArea;
use App\Domain\Location\Models\AddressDistrict;
use App\Domain\Location\Models\BdLocation;
use Illuminate\Database\Eloquent\Collection;

/**
 * The District → Area list every address is chosen from (D46): what the
 * storefronts, the panels and the mobile app show, always from the database.
 *
 * A district's id is the older list's (`district:30:26`), so a storefront can
 * match an address it saved before; an area's is its own (`area:26:savar`).
 */
class AddressDirectory
{
    /**
     * The districts that are on, by name.
     *
     * @return list<array{id: string, name: array{en: string, bn: string}, zone: string, aliases: list<string>, division: string|null}>
     */
    public function districts(): array
    {
        return array_values(AddressDistrict::query()
            ->where('is_active', true)
            ->whereHas('district', fn ($district) => $district->where('is_active', true))
            ->with('district')
            ->orderBy('name_en')
            ->get()
            ->map(fn (AddressDistrict $district) => [
                'id' => DeliveryAreas::publicId($district->district),
                'name' => $district->names(),
                'zone' => $district->zone->value,
                'aliases' => $district->aliases,
                'division' => $district->division_en,
            ])
            ->all());
    }

    /**
     * The areas of a district that are on, by name; null when the id names no
     * active district.
     *
     * @return list<array{id: string, name: array{en: string, bn: string}, zone: string, aliases: list<string>, replaces: string|null, postal_code: string|null, postal_codes: list<string>}>|null
     */
    public function areas(string $districtId): ?array
    {
        $district = $this->district($districtId);

        return $district === null ? null : array_values($this->activeAreas($district)
            ->map(fn (AddressArea $area) => [
                'id' => $area->area_key,
                'name' => $area->names(),
                'zone' => ($area->zone ?? $district->zone)->value,
                'aliases' => $area->aliases,
                // The older list's id for the same place, so an address saved
                // with it can be shown as this area.
                'replaces' => $area->upazila === null ? null : DeliveryAreas::publicId($area->upazila),
                // The postcode it suggests first, then the others it may have.
                'postal_code' => $area->postal_code,
                'postal_codes' => $area->postcodes(),
            ])
            ->all());
    }

    /** The active district an id names: `district:30:26`, or its `bd_locations` id. */
    public function district(string|int $id): ?AddressDistrict
    {
        $locationId = is_int($id) || ctype_digit($id)
            ? (int) $id
            : $this->locationId($id);

        return $locationId === null ? null : AddressDistrict::query()
            ->where('district_id', $locationId)
            ->where('is_active', true)
            ->whereHas('district', fn ($district) => $district->where('is_active', true))
            ->first();
    }

    /**
     * The active area an id names. The id of a place merged into another (it
     * was listed twice) names the area it joined, so an address saved with it
     * still works.
     */
    public function find(string $areaKey): ?AddressArea
    {
        if (strlen($areaKey) > 80) {
            return null;
        }

        $into = AddressArea::query()->where('area_key', $areaKey)->whereNotNull('merged_into_id')
            ->with('mergedInto:id,area_key')->first(['id', 'merged_into_id']);

        if ($into?->mergedInto !== null) {
            $areaKey = $into->mergedInto->area_key;
        }

        return AddressArea::query()
            ->where('area_key', $areaKey)
            ->where('is_active', true)
            ->whereHas('addressDistrict', fn ($district) => $district->where('is_active', true))
            ->with(['district.parentLocation', 'upazila', 'addressDistrict'])
            ->first();
    }

    /** The zone an area is in: its own, else its district's. */
    public function zoneOf(AddressArea $area): DeliveryArea
    {
        return $area->zone ?? $area->addressDistrict->zone ?? DeliveryArea::unclassified();
    }

    /**
     * @return Collection<int, AddressArea>
     */
    protected function activeAreas(AddressDistrict $district): Collection
    {
        return AddressArea::query()
            ->where('district_id', $district->district_id)
            ->where('is_active', true)
            ->with('upazila')
            ->orderBy('name_en')
            ->get();
    }

    protected function locationId(string $publicId): ?int
    {
        $parts = explode(':', $publicId);

        if (count($parts) !== 3 || $parts[0] !== 'district' || strlen($parts[1]) > 32 || strlen($parts[2]) > 32) {
            return null;
        }

        return BdLocation::query()
            ->where('type', 'district')
            ->where('source_parent_id', $parts[1])
            ->where('source_id', $parts[2])
            ->value('id');
    }
}
