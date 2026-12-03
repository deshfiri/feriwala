<?php

namespace App\Domain\Website\Models;

use App\Casts\MoneyCast;
use App\Concerns\HasPublicId;
use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\WebsiteCouponDiscount;
use App\Domain\Website\Enums\WebsiteCouponScope;
use App\Domain\Website\Enums\WebsiteCouponType;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A coupon a partner made for one of their websites (D44).
 *
 * The discount comes out of the partner's own profit. What it may take off a
 * particular order is decided by {@see WebsiteCouponDiscount},
 * never here.
 *
 * @property int $id
 * @property string $public_id
 * @property int $website_id
 * @property string $code
 * @property string|null $description
 * @property WebsiteCouponType $type
 * @property string $currency_code
 * @property Money|null $amount_off
 * @property string|null $percent_off
 * @property Money|null $min_order_amount
 * @property Money|null $max_discount_amount
 * @property WebsiteCouponScope $applies_to
 * @property bool $include_subcategories
 * @property int|null $eligible_quantity
 * @property int|null $usage_limit
 * @property int|null $usage_limit_per_customer
 * @property bool $is_active
 * @property CarbonImmutable|null $starts_at
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read Website $website
 * @property-read Collection<int, Product> $products
 * @property-read Collection<int, Category> $categories
 * @property-read Collection<int, Brand> $brands
 * @property-read Collection<int, WebsiteCouponUse> $uses
 */
class WebsiteCoupon extends Model
{
    use HasPublicId;

    protected $guarded = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WebsiteCouponType::class,
            'applies_to' => WebsiteCouponScope::class,
            'amount_off' => MoneyCast::class,
            'min_order_amount' => MoneyCast::class,
            'max_discount_amount' => MoneyCast::class,
            'percent_off' => 'string',
            'include_subcategories' => 'boolean',
            'eligible_quantity' => 'integer',
            'usage_limit' => 'integer',
            'usage_limit_per_customer' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'immutable_datetime',
            'expires_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * @return BelongsTo<Website, $this>
     */
    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    /**
     * @return BelongsToMany<Product, $this>
     */
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class, 'website_coupon_products');
    }

    /**
     * @return BelongsToMany<Category, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'website_coupon_categories');
    }

    /**
     * @return BelongsToMany<Brand, $this>
     */
    public function brands(): BelongsToMany
    {
        return $this->belongsToMany(Brand::class, 'website_coupon_brands');
    }

    /**
     * @return HasMany<WebsiteCouponUse, $this>
     */
    public function uses(): HasMany
    {
        return $this->hasMany(WebsiteCouponUse::class);
    }

    /**
     * Uses that count: on orders that were not cancelled.
     *
     * @return HasMany<WebsiteCouponUse, $this>
     */
    public function countedUses(): HasMany
    {
        return $this->uses()->whereHas('order', fn (Builder $order) => $order->where('status', '!=', OrderStatus::Cancelled->value));
    }

    /**
     * A code as somebody typed it, whatever its capitals and spaces.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithCode(Builder $query, string $code): void
    {
        $query->whereRaw('upper(code) = ?', [self::normaliseCode($code)]);
    }

    /**
     * Switched on and not past its end: worth showing a coupon box for.
     *
     * @param  Builder<self>  $query
     */
    public function scopeUsable(Builder $query, ?CarbonImmutable $at = null): void
    {
        $at ??= CarbonImmutable::now();

        $query->where('is_active', true)
            ->where(fn (Builder $open) => $open->whereNull('expires_at')->orWhere('expires_at', '>', $at));
    }

    public static function normaliseCode(string $code): string
    {
        return mb_strtoupper(trim($code));
    }
}
