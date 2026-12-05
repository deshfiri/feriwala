<?php

namespace App\Domain\Location\Models;

use App\Domain\Billing\Enums\DeliveryArea;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * An area of a district, as a customer chooses it (D46).
 *
 * `area_key` (`area:26:savar`) is the id kept outside this database — on
 * orders, in storefronts' saved addresses — and never changes, whatever the
 * area is renamed to or wherever it is moved.
 *
 * @property int $id
 * @property string $area_key
 * @property int $district_id
 * @property string $name_en
 * @property string|null $name_bn
 * @property list<string> $aliases
 * @property DeliveryArea|null $zone its own zone; null follows the district
 * @property int|null $upazila_id the old address list's place that means this area
 * @property int|null $suggested_district_id where the audit thinks it belongs
 * @property list<string> $similar_to names the audit thinks are the same place
 * @property bool $zone_check the audit asks whether its zone is right
 * @property string|null $postal_code the postcode it suggests
 * @property list<string> $postal_code_candidates other postcodes it may have
 * @property int|null $merged_into_id the area it was merged into: the same place, listed twice
 * @property-read AddressArea|null $mergedInto
 * @property bool $is_active
 * @property-read BdLocation $district
 * @property-read BdLocation|null $upazila
 * @property-read AddressDistrict|null $addressDistrict
 */
class AddressArea extends Model
{
    public const KEY_PREFIX = 'area:';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'similar_to' => 'array',
            'postal_code_candidates' => 'array',
            'zone' => DeliveryArea::class,
            'zone_check' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * The postcodes it may have, the one it suggests first.
     *
     * @return list<string>
     */
    public function postcodes(): array
    {
        return array_values(array_unique(array_filter([$this->postal_code, ...$this->postal_code_candidates])));
    }

    /**
     * @return BelongsTo<AddressArea, $this>
     */
    public function mergedInto(): BelongsTo
    {
        return $this->belongsTo(AddressArea::class, 'merged_into_id');
    }

    /**
     * @return BelongsTo<BdLocation, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(BdLocation::class, 'district_id');
    }

    /**
     * @return BelongsTo<BdLocation, $this>
     */
    public function upazila(): BelongsTo
    {
        return $this->belongsTo(BdLocation::class, 'upazila_id');
    }

    /**
     * @return HasOne<AddressDistrict, $this>
     */
    public function addressDistrict(): HasOne
    {
        return $this->hasOne(AddressDistrict::class, 'district_id', 'district_id');
    }

    /**
     * As an address form and the mobile app are given it.
     *
     * @return array{id: string, name: array{en: string, bn: string}}
     */
    public function toOption(): array
    {
        return ['id' => $this->area_key, 'name' => $this->names()];
    }

    /** @return array{en: string, bn: string} */
    public function names(): array
    {
        return ['en' => $this->name_en, 'bn' => $this->name_bn ?? $this->name_en];
    }
}
