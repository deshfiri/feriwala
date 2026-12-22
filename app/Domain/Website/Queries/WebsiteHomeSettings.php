<?php

namespace App\Domain\Website\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Website\Actions\ArrangeWebsiteHome;
use App\Domain\Website\Actions\ManageWebsiteLabels;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Home\ProductLabels;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteLabel;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Search\Search;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * What the partner's "Home page" settings show (D52): the sections as they
 * stand with the products and categories picked for each, the categories that
 * can be picked, and the shop's labels. Product search for a section is
 * separate ({@see productMatches()}), asked for only while picking.
 */
class WebsiteHomeSettings
{
    /** Most products one search returns. */
    public const MATCHES = 20;

    public function __construct(
        protected StorefrontHomeSections $sections,
        protected WebsiteCategories $categories,
        protected ManageWebsiteLabels $labels,
        protected ProductMediaStore $media,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Website $website): array
    {
        $arrangement = $this->sections->arrangement($website);

        $productIds = [];

        foreach ($arrangement as $section) {
            if ($section['kind'] === HomeSections::PRODUCTS) {
                $productIds = [...$productIds, ...$section['picked']];
            }
        }

        $products = $this->productQuery($website)->whereIn('website_products.id', $productIds)->get()->keyBy('id');
        $categories = $this->categories->chosen($website)->keyBy('id');

        return [
            'sections' => array_map(fn (array $section) => [
                'key' => $section['key'],
                'kind' => $section['kind'],
                'title' => $section['title'],
                'default_title' => HomeSections::defaultTitle($section['key']),
                'enabled' => $section['enabled'],
                'limit' => $section['limit'],
                'picked' => $this->picked($section['kind'], $section['picked'], $products, $categories),
                // Which built-in labels fill it after the hand-picked ones.
                'labels' => HomeSections::ALL[$section['key']]['label'],
            ], $arrangement),
            'categories' => $categories->values()->map(fn (Category $category) => $this->category($category))->all(),
            'labels' => $this->labels($website),
            'most' => HomeSections::MOST,
            'title_length' => ArrangeWebsiteHome::TITLE_LENGTH,
            'label_limits' => ['most' => ProductLabels::MOST, 'per_product' => ProductLabels::MOST_PER_PRODUCT],
        ];
    }

    /**
     * The shop's labels as the screens show them.
     *
     * @return list<array<string, mixed>>
     */
    public function labels(Website $website): array
    {
        return array_values($this->labels->all($website)
            ->loadCount('products')
            ->map(fn (WebsiteLabel $label) => [
                'id' => $label->public_id,
                'key' => $label->key,
                'name' => $label->name,
                'background' => $label->background,
                'color' => $label->color,
                'built_in' => $label->isBuiltIn(),
                'products_count' => (int) $label->getAttribute('products_count'),
            ])
            ->all());
    }

    /**
     * What was picked for a section, as the screen shows it; anything since
     * gone from the shop left out.
     *
     * @param  list<int>  $ids
     * @param  Collection<int, WebsiteProduct>  $products  keyed by id
     * @param  Collection<int, Category>  $categories  keyed by id
     * @return list<array<string, mixed>>
     */
    protected function picked(string $kind, array $ids, Collection $products, Collection $categories): array
    {
        $picked = [];

        foreach ($ids as $id) {
            if ($kind === HomeSections::CATEGORIES) {
                $category = $categories->get($id);

                if ($category !== null) {
                    $picked[] = $this->category($category);
                }
            } else {
                $selection = $products->get($id);

                if ($selection !== null) {
                    $picked[] = $this->product($selection);
                }
            }
        }

        return $picked;
    }

    /**
     * This website's own products found by the search: by name, the way the
     * catalogue finds one, or by BPC.
     *
     * @return list<array<string, mixed>>
     */
    public function productMatches(Website $website, string $search): array
    {
        $search = trim($search);

        if (mb_strlen($search) < 2) {
            return [];
        }

        return array_values($this->productQuery($website)
            ->whereHas('product', fn (Builder $query) => Search::in($query, $search, [
                Search::product('products.id'),
                Search::code('products.sku'),
            ]))
            ->orderByDesc('website_products.id')
            ->limit(self::MATCHES)
            ->get()
            ->map(fn (WebsiteProduct $selection) => $this->product($selection))
            ->all());
    }

    /**
     * @return Builder<WebsiteProduct>
     */
    protected function productQuery(Website $website): Builder
    {
        return WebsiteProduct::query()
            ->where('website_products.website_id', $website->id)
            ->with([
                'product:id,public_id,name,sku',
                'product.media' => fn ($query) => $query->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')->limit(1),
            ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function product(WebsiteProduct $selection): array
    {
        $image = $selection->product->media->first();

        return [
            'id' => $selection->public_id,
            'name' => $selection->product->name,
            'sku' => $selection->product->sku,
            'image' => $image === null ? null : $this->media->url($image->path, $image->disk),
            'status' => $selection->status->value,
            'status_label' => __('website.product_statuses.'.$selection->status->value),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function category(Category $category): array
    {
        return [
            'id' => $category->public_id,
            'name' => $category->name,
            'parent' => $category->parent?->name,
        ];
    }
}
