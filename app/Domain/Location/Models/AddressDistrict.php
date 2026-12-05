<?php

namespace App\Domain\Location\Models;

use App\Domain\Billing\Enums\DeliveryArea;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A district as addresses show it, and the delivery zone its areas follow
 * unless one is given its own (D46).
 *
 * @property int $id
 * @property int $district_id
 * @property string $name_en
 * @property string|null $name_bn
 * @property list<string> $aliases
 * @property DeliveryArea $zone
 * @property string|null $division_en its division, as an address names it
 * @property bool $is_active
 * @property-read BdLocation $district
 */
class AddressDistrict extends Model
{
    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'aliases' => 'array',
            'zone' => DeliveryArea::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<BdLocation, $this>
     */
    public function district(): BelongsTo
    {
        return $this->belongsTo(BdLocation::class, 'district_id');
    }

    /** @return array{en: string, bn: string} */
    public function names(): array
    {
        return ['en' => $this->name_en, 'bn' => $this->name_bn ?? $this->name_en];
    }
}
