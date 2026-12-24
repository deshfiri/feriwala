<?php

namespace App\Domain\Billing\Models;

use App\Domain\Package\Models\Package;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A package a coupon is limited to (`include`) or kept from (`exclude`) (D124).
 *
 * With any `include` rows, the coupon works on those packages only. An
 * `exclude` row keeps it off that package whatever else allows it.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int $package_id
 * @property string $rule
 * @property CarbonImmutable|null $created_at
 * @property-read Package $package
 */
class CouponPackage extends Model
{
    public const INCLUDE = 'include';

    public const EXCLUDE = 'exclude';

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime'];
    }

    /**
     * @return BelongsTo<Coupon, $this>
     */
    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    /**
     * @return BelongsTo<Package, $this>
     */
    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }
}
