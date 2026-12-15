<?php

namespace App\Domain\Order\Queries;

use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Catalog\Enums\SalesChannel;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\Catalog\WholesalePriceResolver;
use App\Domain\Inventory\Queries\StockAvailability;

/**
 * The products a wholesale order's Edit order may add (D70): what this business
 * may buy now, at its wholesale price for the least it may buy, with its photo
 * and stock. The same answer the storefront picker gives, so the one picker
 * shows both ({@see StorefrontProductOptions}). No warehouse is named.
 */
class WholesaleProductOptions
{
    private const LIMIT = 40;

    public function __construct(
        protected ProductEligibility $eligibility,
        protected WholesalePriceResolver $prices,
        protected StockAvailability $stock,
        protected StorefrontProductOptions $storefront,
    ) {}

    /**
     * @return list<array{sku: string, label: string, price: array<string, mixed>, image: string|null, stock: int|null, minimum: int}>
     */
    public function search(BusinessAccount $account, string $search): array
    {
        $search = trim($search);
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search).'%';

        $products = $this->eligibility->query($account, SalesChannel::Wholesale)
            ->when($search !== '', fn ($query) => $query->where(fn ($match) => $match
                ->where('name', 'ilike', $like)
                ->orWhere('sku', 'ilike', $like)
                ->orWhereHas('variants', fn ($variants) => $variants->where('sku', 'ilike', $like))))
            ->with([
                'variants' => fn ($variants) => $variants->where('is_active', true)->with('values'),
                'media' => fn ($media) => $media->where('type', ProductMedia::TYPE_IMAGE)->orderBy('position'),
            ])
            ->withCount('variants')
            ->orderBy('name')
            ->limit(self::LIMIT)
            ->get();

        $options = [];
        $units = [];

        foreach ($products as $product) {
            /** @var Product $product */
            $minimum = max(1, $product->min_order_quantity);

            if ((int) $product->getAttribute('variants_count') === 0) {
                $options[] = [
                    'sku' => $product->sku,
                    'label' => $product->name,
                    'price' => $this->prices->unitPrice($product, null, $minimum)->jsonSerialize(),
                    'image' => $this->storefront->photo($product, null),
                    'minimum' => $minimum,
                ];
                $units[] = ['sku' => $product->sku, 'product_id' => $product->id, 'variant_id' => null];

                continue;
            }

            foreach ($product->variants as $variant) {
                $options[] = [
                    'sku' => $variant->sku,
                    'label' => $product->name.' — '.$variant->values->pluck('value')->implode(' / '),
                    'price' => $this->prices->unitPrice($product, $variant, $minimum)->jsonSerialize(),
                    'image' => $this->storefront->photo($product, $variant->id),
                    'minimum' => $minimum,
                ];
                $units[] = ['sku' => $variant->sku, 'product_id' => $product->id, 'variant_id' => $variant->id];
            }
        }

        $stock = $this->stock->forUnits($units, $account);

        return array_map(fn (array $option) => $option + [
            'stock' => isset($stock[$option['sku']]) ? (int) $stock[$option['sku']]['quantity'] : null,
        ], $options);
    }
}
