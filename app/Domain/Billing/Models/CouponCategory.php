<?php

namespace App\Domain\Billing\Models;

use App\Domain\Catalog\Models\Category;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A category a wholesale coupon is limited to (`include`) or kept from (`exclude`) (D124).
 *
 * With any `include` rows, the coupon comes off those categories only. An
 * `exclude` row keeps it off that category whatever else allows it.
 *
 * @property int $id
 * @property int $coupon_id
 * @property int $category_id
 * @property string $rule
 * @property CarbonImmutable|null $created_at
 * @property-read Category $category
 */
class CouponCategory extends Model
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
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
