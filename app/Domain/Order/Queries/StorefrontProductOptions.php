<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Catalog\Search\ProductSearch;
use App\Domain\Inventory\Queries\PartnerStockAvailability;
use App\Domain\Order\ManualOrderPrice;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderItem;
use App\Domain\Package\Entitlements;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use Illuminate\Support\Collection;

/**
 * What a storefront can sell, as the order pickers show it: each product (or
 * variation) with its selling price today, its photo and what is left to sell.
 * The New order form, the partner's Edit order and Banij staff's Edit order
 * all search through here, so every picker shows the same thing.
 *
 * A storefront's customers are sold what it publishes ({@see search()}). An
 * order the partner takes by hand is sold from the whole catalogue they are
 * eligible for, published anywhere or not (D144, {@see searchCatalogue()}).
 */
class StorefrontProductOptions
{
    private const int LIMIT = 40;

    public function __construct(
        protected ProductMediaStore $images,
        protected ProductSearch $search,
        protected ProductEligibility $eligibility,
        protected ManualOrderPrice $manualPrices,
        protected Entitlements $entitlements,
    ) {}

    /**
     * What an order may still be given: the whole catalogue when its partner
     * took it by hand, what its storefront publishes when a customer placed it.
     *
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null}>
     */
    public function forOrder(Order $order, Website $website, string $search): array
    {
        return $order->placed_manually ? $this->searchCatalogue($website, $search) : $this->search($website, $search);
    }

    /**
     * Up to 40 products (or `$limit`) the partner is eligible to sell matching
     * `$search`, at the price a manual order takes them at. What this storefront publishes
     * comes first. Nothing is selected or published by being listed here.
     *
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null}>
     */
    public function searchCatalogue(Website $website, string $search, int $limit = self::LIMIT): array
    {
        $search = trim($search);
        $account = $website->businessAccount;
        $published = WebsiteProduct::query()
            ->selectRaw('count(*)')
            ->where('website_id', $website->id)
            ->whereColumn('website_products.product_id', 'products.id')
            ->published();

        $products = $this->eligibility->query($account, SalesChannel::PartnerSelling)
            ->when($search !== '', fn ($query) => $this->search->apply($query, $search))
            ->with([
                'category.parent',
                'variants' => fn ($variants) => $variants->where('is_active', true)->with('values'),
                'media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'),
            ])
            ->withCount('variants')
            ->orderByDesc($published)
            ->orderBy('name')
            ->orderBy('products.id')
            ->limit($limit)
            ->get();

        /** @var Collection<int, WebsiteProduct> $selections */
        $selections = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->whereIn('product_id', $products->modelKeys())
            ->get()
            ->keyBy('product_id');

        $package = $this->entitlements->activePackage($account)?->package;
        $currency = $website->currency_code;
        $options = [];

        foreach ($products as $product) {
            // Sold by its variations, and none of them is switched on.
            if ($product->variants->isEmpty() && (int) $product->getAttribute('variants_count') > 0) {
                continue;
            }

            foreach ($product->variants->isEmpty() ? [null] : $product->variants as $variant) {
                $price = $this->manualPrices->for($product, $variant, $selections->get($product->id), $package);

                if ($price->currency->value !== $currency || ! $price->isPositive()) {
                    continue;
                }

                $options[] = [
                    'sku' => $variant === null ? $product->sku : $variant->sku,
                    'label' => $variant === null ? $product->name : $product->name.' — '.$variant->values->pluck('value')->implode(' / '),
                    'price' => $price->jsonSerialize(),
                    'image' => $this->photo($product, $variant?->id),
                ];
            }
        }

        return $this->withStock($options, $account);
    }

    /**
     * Up to 40 published products matching `$search` by name or SKU.
     *
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null}>
     */
    public function search(Website $website, string $search): array
    {
        $search = trim($search);

        $selections = WebsiteProduct::query()
            ->where('website_id', $website->id)
            ->published()
            ->whereHas('product')
            ->when($search !== '', fn ($query) => $this->search->apply($query, $search, 'website_products.product_id'))
            ->with([
                'product.variants' => fn ($variants) => $variants->where('is_active', true)->with('values'),
                'product.media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'),
            ])
            ->orderByDesc('website_products.id')
            ->limit(self::LIMIT)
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

        return $this->withStock($options, $website->businessAccount);
    }

    /**
     * What is left to sell, as the storefront's own inventory answers it.
     *
     * @param  list<array{sku: string, label: string, price: array<string, mixed>, image: string|null}>  $options
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null}>
     */
    protected function withStock(array $options, BusinessAccount $account): array
    {
        $stock = app(PartnerStockAvailability::class)->forSkus(array_column($options, 'sku'), $account);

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
    public function photo(Product $product, ?int $variantId): ?string
    {
        $media = ($variantId === null ? null : $product->media->firstWhere('product_variant_id', $variantId))
            ?? $product->media->first();

        return $media instanceof ProductMedia ? $this->images->url($media->path, $media->disk) : null;
    }
}
