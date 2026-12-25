<?php

namespace App\Domain\Wholesale\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a wholesale product must still earn after a coupon, and what it costs
 * to run (D124): set once for every product, and changed for a category or a
 * product. A product's own rule comes first, then its category's, then the
 * category above, then the general rule; each figure on its own, so a product
 * can change only its minimum profit and keep the general running cost.
 *
 * @property int $id
 * @property string $public_id
 * @property string $scope global | category | product
 * @property int|null $category_id
 * @property int|null $product_id
 * @property Money|null $minimum_profit a unit's least profit, in Taka
 * @property int|null $minimum_profit_basis_points a unit's least profit as a share of its wholesale price (1000 = 10%)
 * @property Money|null $operational_cost what selling one unit costs to run
 * @property string $currency_code
 * @property bool $coupons_allowed
 * @property int|null $updated_by
 * @property CarbonImmutable|null $updated_at
 * @property-read Category|null $category
 * @property-read Product|null $product
 */
class WholesaleProfitRule extends Model
{
    use HasPublicId;

    public const GLOBAL = 'global';

    public const CATEGORY = 'category';

    public const PRODUCT = 'product';

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'minimum_profit' => MoneyCast::class,
            'minimum_profit_basis_points' => 'integer',
            'operational_cost' => MoneyCast::class,
            'coupons_allowed' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeGeneral(Builder $query): void
    {
        $query->where('scope', self::GLOBAL);
    }
}
