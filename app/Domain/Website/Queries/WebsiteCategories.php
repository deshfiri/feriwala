<?php

namespace App\Domain\Website\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The categories of a website: Banij's own, decided by what it sells (D45).
 *
 * Nobody picks them. A product carries its catalogue category with it, so the
 * category is on the shop from the moment its first product is on sale there,
 * and gone with the last one. They stand in the catalogue's order, a
 * subcategory under the category above it.
 */
class WebsiteCategories
{
    public function __construct(protected StorefrontSelections $selections) {}

    /**
     * What the storefront shows: the categories of the products on sale, each
     * with its `position` in the whole list and the `published_at` of the
     * newest product in it.
     *
     * @return Builder<Category>
     */
    public function shown(Website $website): Builder
    {
        return $this->arranged($this->selections->query($website))
            ->where('is_active', true)
            ->where(fn (Builder $query) => $query->whereNull('parent_id')->orWhere('parent_is_active', true));
    }

    /**
     * Every category of the products the partner has chosen, published or not,
     * with how many of them it holds (`products_count`).
     *
     * @return Collection<int, Category>
     */
    public function chosen(Website $website): Collection
    {
        return $this->arranged(WebsiteProduct::query()->where('website_products.website_id', $website->id))
            ->orderBy('position')
            ->get()
            ->toBase();
    }

    /**
     * @param  Builder<WebsiteProduct>  $selections
     * @return Builder<Category>
     */
    protected function arranged(Builder $selections): Builder
    {
        $held = $selections
            ->join('products as held_product', 'held_product.id', '=', 'website_products.product_id')
            ->groupBy('held_product.category_id')
            ->select('held_product.category_id')
            ->selectRaw('COUNT(*) as products_count, MAX(website_products.published_at) as published_at');

        $categories = Category::query()
            ->joinSub($held, 'held', 'held.category_id', '=', 'categories.id')
            ->leftJoin('categories as parents', 'parents.id', '=', 'categories.parent_id')
            ->select('categories.*', 'held.products_count', 'held.published_at', 'parents.is_active as parent_is_active')
            ->selectRaw('ROW_NUMBER() OVER (ORDER BY COALESCE(parents.sort_order, categories.sort_order), COALESCE(parents.id, categories.id), categories.parent_id IS NOT NULL, categories.sort_order, categories.id) as position');

        return Category::query()->fromSub($categories, 'categories')->with('parent');
    }
}
