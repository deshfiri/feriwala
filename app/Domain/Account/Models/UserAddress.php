<?php

namespace App\Domain\Account\Models;

use App\Domain\Account\Enums\AddressType;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An address held against an account (§5.2).
 *
 * @property AddressType $type
 * @property string|null $area_id the area it names (`area:26:savar`); division, postcode and country come from it
 * @property string|null $division
 * @property string|null $country_code
 */
class UserAddress extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'type' => AddressType::class,
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The address of one kind a person uses now: their default, else the latest.
     *
     * @param  Builder<UserAddress>  $query
     */
    public function scopeCurrentFor(Builder $query, int $userId, AddressType $type): void
    {
        $query->where('user_id', $userId)
            ->where('type', $type->value)
            ->orderByDesc('is_default')
            ->orderByDesc('id');
    }

    /**
     * A flat snapshot for storing on an order.
     *
     * Orders keep their own copy so that editing an address later never rewrites
     * where a past order was actually delivered (contract §6.2).
     *
     * @return array<string, string|null>
     */
    public function toSnapshot(): array
    {
        return [
            'contact_name' => $this->contact_name,
            'contact_mobile' => $this->contact_mobile,
            'line_1' => $this->line_1,
            'line_2' => $this->line_2,
            'area' => $this->area,
            'city' => $this->city,
            'district' => $this->district,
            'postcode' => $this->postcode,
            'country' => $this->country,
            // Only for an address chosen by its area, so older snapshots stay as they were.
            ...array_filter([
                'area_id' => $this->area_id,
                'division' => $this->division,
                'country_code' => $this->country_code,
            ], fn (?string $value) => $value !== null),
        ];
    }
}
