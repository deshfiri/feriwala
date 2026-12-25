<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Catalog\Search\ProductSearch;

/**
 * The catalogue's products, a page at a time, for a wholesale coupon's
 * "Only these products" and "Never these products" (D124): each with its
 * name, BPC and first photo, the way the website coupon picker lists a
 * website's own products.
 */
class CouponProductChoices
{
    /** Rows a page holds before "Load more". */
    public const PAGE = 20;

    public function __construct(
        protected ProductSearch $search,
        protected ProductMediaStore $media,
    ) {}

    /**
     * @return array{data: list<array{id: string, name: string, sku: string|null, image: string|null}>, has_more: bool}
     */
    public function page(string $term, int $page = 1): array
    {
        $products = $this->search->apply(Product::query(), $term)
            ->orderBy('name')
            ->orderBy('id')
            ->offset((max(1, $page) - 1) * self::PAGE)
            // One more than the page shows, to know whether another follows.
            ->limit(self::PAGE + 1)
            ->get(['id', 'public_id', 'name', 'sku']);

        return [
            'data' => $this->withPhotos($products->take(self::PAGE)->all()),
            'has_more' => $products->count() > self::PAGE,
        ];
    }

    /**
     * Products a coupon already holds, in the same shape.
     *
     * @param  array<int, Product>  $products
     * @return list<array{id: string, name: string, sku: string|null, image: string|null}>
     */
    public function withPhotos(array $products): array
    {
        if ($products === []) {
            return [];
        }

        $collection = Product::query()->getModel()->newCollection($products)
            ->load(['media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position')]);

        return array_values($collection->map(function (Product $product): array {
            $photo = $product->media->first();

            return [
                'id' => (string) $product->public_id,
                'name' => (string) $product->name,
                'sku' => $product->sku,
                'image' => $photo instanceof ProductMedia ? $this->media->url($photo->path, $photo->disk) : null,
            ];
        })->all());
    }
}
