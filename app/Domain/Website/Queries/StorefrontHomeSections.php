<?php

namespace App\Domain\Website\Queries;

use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteHomeSection;
use App\Domain\Website\Models\WebsiteProduct;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * A storefront's home page sections (D52): how the partner arranged them, and
 * what each one shows right now.
 *
 * A product section shows, without repeats and up to its limit: the products
 * the partner picked, in their order; then products carrying the section's
 * label, newest first; then the section's automatic choice. Products filled
 * automatically are not repeated from an earlier section, so "Trending" and
 * "Best sellers" do not show the same twelve. Everything is drawn from what
 * the website has on sale ({@see StorefrontSelections}), so a picked product
 * that is no longer on sale simply drops out.
 *
 * The featured categories are the ones picked, in their order, or else the
 * shop's top categories in the catalogue's order — only ever categories it has
 * something on sale in.
 *
 * @phpstan-type Arranged array{
 *     key: string,
 *     kind: string,
 *     title: string|null,
 *     enabled: bool,
 *     limit: int,
 *     picked: list<int>,
 * }
 * @phpstan-type Shown array{
 *     key: string,
 *     kind: string,
 *     title: string,
 *     limit: int,
 *     browse: array<string, string>|null,
 *     products: Collection<int, WebsiteProduct>,
 *     categories: Collection<int, Category>,
 * }
 */
class StorefrontHomeSections
{
    public function __construct(
        protected StorefrontSelections $selections,
        protected StorefrontProductListing $listing,
        protected WebsiteCategories $categories,
    ) {}

    /**
     * Every section, as the partner left it or as it starts, in their order.
     * `picked` holds selection ids for a product section, category ids for
     * the categories one.
     *
     * @return list<Arranged>
     */
    public function arrangement(Website $website): array
    {
        /** @var Collection<string, WebsiteHomeSection> $saved */
        $saved = $website->homeSections()->with('items')->get()->keyBy('key');

        $sections = [];

        foreach (HomeSections::keys() as $index => $key) {
            $row = $saved->get($key);
            $kind = HomeSections::kind($key);

            $sections[] = [
                'key' => $key,
                'kind' => $kind,
                // A title left blank, or only spaces, is no title: the default shows.
                'title' => filled($row?->title) ? trim((string) $row->title) : null,
                'enabled' => $row === null ? true : $row->is_enabled,
                'limit' => $row === null ? HomeSections::ALL[$key]['limit'] : $row->item_limit,
                'picked' => $row === null ? [] : $this->picked($row, $kind),
                // A section saved before one was added to the list keeps its place; a new one goes last.
                'order' => $row === null ? 1000 + $index : $row->position,
            ];
        }

        usort($sections, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return array_map(function (array $section) {
            unset($section['order']);

            return $section;
        }, $sections);
    }

    /**
     * The ids picked for a section, in the partner's order.
     *
     * @return list<int>
     */
    protected function picked(WebsiteHomeSection $row, string $kind): array
    {
        $ids = [];

        foreach ($row->items as $item) {
            $id = $kind === HomeSections::CATEGORIES ? $item->category_id : $item->website_product_id;

            if ($id !== null) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * What the home page shows: the enabled sections with something in them,
     * in the partner's order, each product loaded with `$relations`.
     *
     * @param  list<string>  $relations
     * @return list<Shown>
     */
    public function shown(Website $website, array $relations, ?CarbonImmutable $at = null): array
    {
        $at ??= CarbonImmutable::now();
        $automaticallyShown = [];
        $shown = [];

        foreach ($this->arrangement($website) as $section) {
            if (! $section['enabled']) {
                continue;
            }

            $products = collect();
            $categories = collect();

            if ($section['kind'] === HomeSections::CATEGORIES) {
                $categories = $this->featuredCategories($website, $section['picked'], $section['limit']);
            } else {
                [$products, $automatic] = $this->products($website, $section, $relations, $at, $automaticallyShown);
                $automaticallyShown = [...$automaticallyShown, ...$automatic];
            }

            if ($products->isEmpty() && $categories->isEmpty()) {
                continue;
            }

            $shown[] = [
                'key' => $section['key'],
                'kind' => $section['kind'],
                'title' => $section['title'] ?? HomeSections::defaultTitle($section['key']),
                'limit' => $section['limit'],
                'browse' => HomeSections::ALL[$section['key']]['browse'],
                'products' => $products,
                'categories' => $categories,
            ];
        }

        return $shown;
    }

    /**
     * @param  Arranged  $section
     * @param  list<string>  $relations
     * @param  list<int>  $automaticallyShown  filled automatically by an earlier section
     * @return array{0: Collection<int, WebsiteProduct>, 1: list<int>}
     */
    protected function products(Website $website, array $section, array $relations, CarbonImmutable $at, array $automaticallyShown): array
    {
        $definition = HomeSections::ALL[$section['key']];
        $limit = $section['limit'];

        /** @var Collection<int, WebsiteProduct> $chosen */
        $chosen = collect();

        if ($section['picked'] !== []) {
            $onSale = $this->selections->query($website)
                ->whereIn('website_products.id', $section['picked'])
                ->with($relations)
                ->get()
                ->keyBy('id');

            foreach ($section['picked'] as $id) {
                $selection = $onSale->get($id);

                if ($selection !== null) {
                    $chosen->push($selection);
                }
            }

            $chosen = $chosen->take($limit);
        }

        if ($chosen->count() < $limit && $definition['label'] !== []) {
            $chosen = $chosen->concat($this->selections->query($website)
                ->whereNotIn('website_products.id', $chosen->pluck('id')->all())
                ->whereHas('labels', fn (Builder $query) => $query->whereIn('website_labels.key', $definition['label']))
                ->orderByDesc('website_products.published_at')
                ->orderByDesc('website_products.id')
                ->limit($limit - $chosen->count())
                ->with($relations)
                ->get());
        }

        $automatic = [];

        if ($chosen->count() < $limit) {
            $auto = $definition['auto'];
            $sort = is_string($auto['sort'] ?? null) ? $auto['sort'] : 'newest';
            $filters = array_filter(
                ['featured' => $auto['featured'] ?? null, 'flash_deal' => $auto['flash_deal'] ?? null],
                fn (mixed $flag) => $flag === true,
            );

            $query = $this->listing->sorted($this->listing->filtered($website, $filters, $at), $sort, $at)
                ->whereNotIn('website_products.id', [...$chosen->pluck('id')->all(), ...$automaticallyShown]);

            // "Best sellers" means something sold: a shop with no sales yet shows none.
            if ($sort === 'best_selling') {
                $query->where('sold_units', '>', 0);
            }

            $filled = $query->limit($limit - $chosen->count())->with($relations)->get();
            $automatic = array_values($filled->pluck('id')->map(fn (mixed $id) => (int) $id)->all());
            $chosen = $chosen->concat($filled);
        }

        return [$chosen->values(), $automatic];
    }

    /**
     * @param  list<int>  $picked
     * @return Collection<int, Category>
     */
    protected function featuredCategories(Website $website, array $picked, int $limit): Collection
    {
        if ($picked !== []) {
            $shown = $this->categories->shown($website)->whereIn('id', $picked)->get()->keyBy('id');

            /** @var Collection<int, Category> $chosen */
            $chosen = collect();

            foreach ($picked as $id) {
                $category = $shown->get($id);

                if ($category !== null && $chosen->count() < $limit) {
                    $chosen->push($category);
                }
            }

            if ($chosen->isNotEmpty()) {
                return $chosen;
            }
        }

        return $this->categories->shown($website)
            ->whereNull('parent_id')
            ->orderBy('position')
            ->limit($limit)
            ->get()
            ->toBase();
    }
}
