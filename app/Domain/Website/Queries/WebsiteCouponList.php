<?php

namespace App\Domain\Website\Queries;

use App\Domain\Catalog\Models\Brand;
use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A website's coupons as its partner sees them, and what a coupon can be
 * limited to: only what this website sells (D44).
 */
class WebsiteCouponList
{
    public const SEARCH_LIMIT = 20;

    /**
     * @return list<array<string, mixed>>
     */
    public function for(Website $website): array
    {
        $now = CarbonImmutable::now();
        $given = $this->given($website);

        return array_values($website->coupons()
            ->with(['products:id,public_id,name,sku', 'products.media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'), 'categories:id,public_id,name', 'brands:id,public_id,name'])
            ->latest('id')
            ->get()
            ->map(fn (WebsiteCoupon $coupon) => [
                'id' => $coupon->public_id,
                'code' => $coupon->code,
                'description' => $coupon->description,
                'type' => $coupon->type->value,
                'amount_off' => $coupon->amount_off?->jsonSerialize(),
                'percent_off' => $coupon->percent_off === null ? null : self::trimPercent($coupon->percent_off),
                'min_order_amount' => $coupon->min_order_amount?->jsonSerialize(),
                'max_discount_amount' => $coupon->max_discount_amount?->jsonSerialize(),
                'applies_to' => $coupon->applies_to->value,
                'include_subcategories' => $coupon->include_subcategories,
                'eligible_quantity' => $coupon->eligible_quantity,
                'usage_limit' => $coupon->usage_limit,
                'usage_limit_per_customer' => $coupon->usage_limit_per_customer,
                'is_active' => $coupon->is_active,
                'starts_at' => $coupon->starts_at?->format('Y-m-d\TH:i'),
                'expires_at' => $coupon->expires_at?->format('Y-m-d\TH:i'),
                'state' => $this->state($coupon, (int) ($given[$coupon->id]['uses'] ?? 0), $now),
                'uses' => (int) ($given[$coupon->id]['uses'] ?? 0),
                'discount_given' => ($given[$coupon->id]['discount'] ?? Money::zero(Currency::from($coupon->currency_code)))->jsonSerialize(),
                'products' => $coupon->products->map(fn (Product $product) => $this->product($product))->all(),
                'categories' => $coupon->categories->map(fn (Category $category) => ['id' => $category->public_id, 'name' => $category->name])->all(),
                'brands' => $coupon->brands->map(fn (Brand $brand) => ['id' => $brand->public_id, 'name' => $brand->name])->all(),
            ])
            ->all());
    }

    /** The states a coupon can be in, as the list filters by them. */
    public const STATES = ['on', 'off', 'scheduled', 'expired', 'used_up'];

    /**
     * The website's coupons narrowed by what was typed (code or description)
     * and by state. A coupon's state depends on how often it was used, so it
     * is narrowed after the list is built; a website holds a handful of
     * coupons, not thousands.
     *
     * @return list<array<string, mixed>>
     */
    public function filtered(Website $website, ?string $search, ?string $state): array
    {
        $needle = $search === null ? '' : mb_strtolower(trim($search));

        return array_values(array_filter($this->for($website), fn (array $coupon) => ($state === null || $coupon['state'] === $state)
            && ($needle === '' || str_contains(mb_strtolower((string) $coupon['code']), $needle)
                || str_contains(mb_strtolower((string) ($coupon['description'] ?? '')), $needle))));
    }

    /**
     * The categories and brands of what this website sells, a subcategory
     * after the category above it.
     *
     * @return array{categories: list<array{id: string, name: string}>, brands: list<array{id: string, name: string}>}
     */
    public function choices(Website $website): array
    {
        $categories = $this->categoryQuery($website)
            ->with('parent:id,name')
            ->get()
            ->map(fn (Category $category) => [
                'id' => $category->public_id,
                'name' => $category->parent === null ? $category->name : $category->parent->name.' › '.$category->name,
            ])
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE);

        $brands = $this->brandQuery($website)->orderBy('name')->get()
            ->map(fn (Brand $brand) => ['id' => $brand->public_id, 'name' => $brand->name]);

        return [
            'categories' => array_values($categories->all()),
            'brands' => array_values($brands->all()),
        ];
    }

    /**
     * Products this website sells, by name or SKU, a page at a time.
     *
     * @return array{data: list<array{id: string, name: string, sku: string, image: string|null}>, has_more: bool}
     */
    public function searchProducts(Website $website, string $term, int $page = 1): array
    {
        $like = '%'.addcslashes(mb_strtolower(trim($term)), '%_\\').'%';

        $products = $this->productQuery($website)
            ->where(fn (Builder $match) => $match
                ->whereRaw('lower(name) like ?', [$like])
                ->orWhereRaw('lower(sku) like ?', [$like]))
            ->orderBy('name')
            ->orderBy('id')
            ->offset((max(1, $page) - 1) * self::SEARCH_LIMIT)
            // One more than the page shows, to know whether another follows.
            ->limit(self::SEARCH_LIMIT + 1)
            ->get(['id', 'public_id', 'name', 'sku']);

        return [
            'data' => array_values($products->take(self::SEARCH_LIMIT)
                ->load(['media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')])
                ->map(fn (Product $product) => $this->product($product))
                ->all()),
            'has_more' => $products->count() > self::SEARCH_LIMIT,
        ];
    }

    /**
     * @return Builder<Product>
     */
    public function productQuery(Website $website): Builder
    {
        return Product::query()->whereIn('id', $this->selected($website)->select('product_id'));
    }

    /**
     * The categories of what it sells, and the ones above them.
     *
     * @return Builder<Category>
     */
    public function categoryQuery(Website $website): Builder
    {
        $direct = $this->productQuery($website)->select('category_id');

        return Category::query()->where(fn (Builder $match) => $match
            ->whereIn('id', $direct)
            ->orWhereIn('id', Category::query()->whereIn('id', clone $direct)->whereNotNull('parent_id')->select('parent_id')));
    }

    /**
     * @return Builder<Brand>
     */
    public function brandQuery(Website $website): Builder
    {
        return Brand::query()->whereIn('id', $this->productQuery($website)->whereNotNull('brand_id')->select('brand_id'));
    }

    /**
     * @return Builder<WebsiteProduct>
     */
    protected function selected(Website $website): Builder
    {
        return WebsiteProduct::query()->where('website_id', $website->id);
    }

    /**
     * Uses that count and what they took off, by coupon.
     *
     * @return array<int, array{uses: int, discount: Money}>
     */
    protected function given(Website $website): array
    {
        return DB::table('website_coupon_uses')
            ->join('website_coupons', 'website_coupons.id', '=', 'website_coupon_uses.website_coupon_id')
            ->join('orders', 'orders.id', '=', 'website_coupon_uses.order_id')
            ->where('website_coupons.website_id', $website->id)
            ->where('orders.status', '!=', OrderStatus::Cancelled->value)
            ->groupBy('website_coupons.id', 'website_coupons.currency_code')
            ->get(['website_coupons.id', 'website_coupons.currency_code', DB::raw('count(*) as uses'), DB::raw('sum(orders.discount) as discount')])
            ->mapWithKeys(fn (object $row) => [(int) $row->id => [
                'uses' => (int) $row->uses,
                'discount' => Money::fromDecimal((string) $row->discount, Currency::from((string) $row->currency_code)),
            ]])
            ->all();
    }

    protected function state(WebsiteCoupon $coupon, int $uses, CarbonImmutable $now): string
    {
        return match (true) {
            ! $coupon->is_active => 'off',
            $coupon->expires_at !== null && $coupon->expires_at->lessThanOrEqualTo($now) => 'expired',
            $coupon->usage_limit !== null && $uses >= $coupon->usage_limit => 'used_up',
            $coupon->starts_at !== null && $coupon->starts_at->greaterThan($now) => 'scheduled',
            default => 'on',
        };
    }

    /**
     * @return array{id: string, name: string, sku: string, image: string|null}
     */
    protected function product(Product $product): array
    {
        $photo = $product->relationLoaded('media') ? $product->media->first() : null;

        return [
            'id' => $product->public_id,
            'name' => $product->name,
            'sku' => $product->sku,
            // Its first photo, for the picker; null without one.
            'image' => $photo instanceof ProductMedia ? app(ProductMediaStore::class)->url($photo->path, $photo->disk) : null,
        ];
    }

    protected static function trimPercent(string $percent): string
    {
        return str_contains($percent, '.') ? rtrim(rtrim($percent, '0'), '.') : $percent;
    }
}
