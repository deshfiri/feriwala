<?php

namespace App\Domain\Order\Queries;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Inventory\Queries\PartnerStockAvailability;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use Illuminate\Support\Collection;

/**
 * What a storefront can sell, as the order pickers show it: each product (or
 * variation) with its selling price today, its photo and what is left to sell.
 * The New order form, the partner's Edit order and Banij staff's Edit order
 * all search through here, so every picker shows the same thing.
 */
class StorefrontProductOptions
{
    public function __construct(protected ProductMediaStore $images) {}

    /**
     * Up to 40 published products matching `$search` by name or SKU.
     *
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null}>
     */
    public function search(Website $website, string $search): array
    {
        $search = trim($search);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        $selections = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->published()
            ->whereHas('product', fn ($query) => $query->when(
                $search !== '',
                fn ($products) => $products->where(fn ($match) => $match->where('name', 'ilike', $like)->orWhere('sku', 'ilike', $like)),
            ))
            ->with([
                'product.variants' => fn ($variants) => $variants->where('is_active', true)->with('values'),
                'product.media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'),
            ])
            ->latest('id')
            ->limit(40)
            ->get();

        $options = [];

        foreach ($selections as $selection) {
            $price = $selection->sellingPrice();
            $product = $selection->product;

            if ($price === null) {
                continue;
            }

            if ($product->variants->isEmpty()) {
                $options[] = ['sku' => $product->sku, 'label' => $product->name, 'price' => $price->jsonSerialize(), 'image' => $this->photo($product, null)];

                continue;
            }

            foreach ($product->variants as $variant) {
                $options[] = [
                    'sku' => $variant->sku,
                    'label' => $product->name.' — '.$variant->values->pluck('value')->implode(' / '),
                    'price' => $price->jsonSerialize(),
                    'image' => $this->photo($product, $variant->id),
                ];
            }
        }

        // What is left to sell, as the storefront's own inventory answers it.
        $stock = app(PartnerStockAvailability::class)->forSkus(array_column($options, 'sku'), $website->businessAccount);

        return array_map(fn (array $option) => $option + [
            'stock' => isset($stock[$option['sku']]) ? (int) $stock[$option['sku']]['quantity'] : null,
        ], $options);
    }

    /**
     * Each order line's photo — its variation's when it has one, otherwise the
     * product's first — keyed by the line's public id. Null where there is none.
     *
     * @param  Collection<int, OrderItem>  $items
     * @return array<string, string|null>
     */
    public function lineImages(Collection $items): array
    {
        $productIds = $items->pluck('product_id')->filter()->unique()->values();

        $media = $productIds->isEmpty() ? collect() : ProductMedia::query()
            ->whereIn('product_id', $productIds)
            ->where('type', ProductMedia::TYPE_IMAGE)
            ->orderBy('position')
            ->get()
            ->groupBy('product_id');

        $images = [];

        foreach ($items as $item) {
            /** @var Collection<int, ProductMedia> $photos */
            $photos = $media->get($item->product_id, collect());
            $chosen = ($item->product_variant_id === null ? null : $photos->firstWhere('product_variant_id', $item->product_variant_id)) ?? $photos->first();

            $images[(string) $item->public_id] = $chosen instanceof ProductMedia ? $this->images->url($chosen->path, $chosen->disk) : null;
        }

        return $images;
    }

    /** The product's own photo, or its variation's when it has one. */
    protected function photo(Product $product, ?int $variantId): ?string
    {
        $media = ($variantId === null ? null : $product->media->firstWhere('product_variant_id', $variantId))
            ?? $product->media->first();

        return $media instanceof ProductMedia ? $this->images->url($media->path, $media->disk) : null;
    }
}
