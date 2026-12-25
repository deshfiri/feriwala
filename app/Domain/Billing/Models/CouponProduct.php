<?php

namespace App\Domain\Billing\Models;

use App\Domain\Catalog\Models\Product;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A product a wholesale coupon is limited to (`include`) or kept from (`exclude`) (D124).
 *
 * With any `include` rows, the coupon comes off those products only. An
 * `exclude` row keeps it off that product whatever else allows it.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int $product_id
 * @property string $rule
 * @property CarbonImmutable|null $created_at
 * @property-read Product $product
 */
class CouponProduct extends Model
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
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
