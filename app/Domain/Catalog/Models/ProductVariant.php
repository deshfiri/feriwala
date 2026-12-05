<?php

namespace App\Domain\Catalog\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Catalog\Data\ProductLogistics;
use App\Domain\Catalog\Enums\WholesalePricingMethod;
use App\Domain\Catalog\Events\WholesalePriceChanged;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * One variation of a product — a combination of attribute values with its own
 * SKU (§11.1).
 *
 * Its combination is fixed once created. Changing "M, Navy" into "L, Navy" in
 * place would make every later record of the old variant describe a garment it
 * never was; a different combination is a new variant, and the old one is
 * switched off.
 *
 * @property int $id
 * @property string $public_id
 * @property int $product_id
 * @property string $sku
 * @property string|null $barcode
 * @property string $combination_key
 * @property string $currency_code
 * @property Money|null $wholesale_price
 * @property Money|null $base_cost
 * @property WholesalePricingMethod $wholesale_pricing_method
 * @property string|null $wholesale_markup_percentage
 * @property int|null $net_weight_grams
 * @property int|null $shipping_weight_grams
 * @property string|null $length_cm
 * @property string|null $width_cm
 * @property string|null $height_cm
 * @property bool|null $ships_by_box
 * @property int|null $pieces_per_box
 * @property int|null $box_weight_grams
 * @property string|null $box_length_cm
 * @property string|null $box_width_cm
 * @property string|null $box_height_cm
 * @property bool|null $is_fragile
 * @property bool $is_active
 * @property int $sort_order
 * @property CarbonImmutable $created_at
 * @property-read Product $product
 * @property-read Collection<int, ProductAttributeValue> $values
 */
class ProductVariant extends Model
{
    use HasPublicId;

    /**
     * The column default, held in memory too so a variant created in this
     * request reads as fixed before it is reloaded.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'wholesale_pricing_method' => 'fixed',
    ];

    protected $guarded = [];

    /**
     * A variation added, changed or removed is the product changing:
     * storefronts find what to re-read by the product's `updated_at`
     * (contract §5.1, P5-22).
     *
     * @var list<string>
     */
    protected $touches = ['product'];

    /**
     * A change to what the calculated wholesale price is worked out from is
     * announced once it commits: Storefront profits not yet credited follow it.
     */
    protected static function booted(): void
    {
        static::updated(function (self $variant): void {
            if ($variant->wasChanged(WholesalePriceChanged::PRICING_FIELDS)) {
                WholesalePriceChanged::announce($variant->product_id);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'wholesale_price' => MoneyCast::class,
            'base_cost' => MoneyCast::class,
            'wholesale_pricing_method' => WholesalePricingMethod::class,
            'wholesale_markup_percentage' => 'decimal:2',
            'net_weight_grams' => 'integer',
            'shipping_weight_grams' => 'integer',
            'length_cm' => 'decimal:2',
            'width_cm' => 'decimal:2',
            'height_cm' => 'decimal:2',
            'ships_by_box' => 'boolean',
            'pieces_per_box' => 'integer',
            'box_weight_grams' => 'integer',
            'box_length_cm' => 'decimal:2',
            'box_width_cm' => 'decimal:2',
            'box_height_cm' => 'decimal:2',
            'is_fragile' => 'boolean',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsToMany<ProductAttributeValue, $this>
     */
    public function values(): BelongsToMany
    {
        return $this->belongsToMany(
            ProductAttributeValue::class,
            'product_variant_values',
            'product_variant_id',
            'product_attribute_value_id',
        )->withPivot('product_attribute_id');
    }

    /**
     * "SKU — Black / M": enough for staff to tell two variations apart without
     * guessing from the SKU alone. Reads `values`, so eager-load it in lists.
     */
    public function label(): string
    {
        $values = $this->values->pluck('value')->filter()->implode(' / ');

        return $values === '' ? $this->sku : $this->sku.' — '.$values;
    }

    /**
     * The wholesale price that applies: this variant's own, else the product's.
     */
    public function effectiveWholesalePrice(): Money
    {
        return $this->wholesale_price ?? $this->product->wholesale_price;
    }

    /**
     * The logistics figures that apply to this variant: its own column where
     * set, the product's otherwise, resolved independently per field (beta-
     * critical batch, Commit 1).
     */
    public function logistics(): ProductLogistics
    {
        return ProductLogistics::forVariant($this);
    }

    /**
     * The canonical key for a set of attribute-value ids.
     *
     * Sorted, so the order values were chosen in cannot make one combination
     * look like two.
     *
     * @param  array<int, int>  $valueIds
     */
    public static function combinationKeyFor(array $valueIds): string
    {
        $ids = array_values(array_unique(array_map('intval', $valueIds)));
        sort($ids);

        return implode('-', $ids);
    }
}
