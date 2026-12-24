<?php

namespace App\Domain\Website\Api;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\ProductDescription;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\Inventory\Queries\PartnerStockAvailability;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteLabel;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Money;
use App\Support\Security\SafeHtml;
use Carbon\CarbonImmutable;

/**
 * One published product, as a storefront receives it (contract §5.1, P5-22).
 *
 * **The price is the website's own selling price** — the promotion where there
 * is one, with the regular price as `compare_at_price`. The wholesale price, the
 * base cost and the margin are **never** here, in this payload or any other on
 * this surface (D12): the storefront cannot see what Banij paid and cannot
 * work out what the partner earns.
 *
 * The category is the product's own in Banij's catalogue, so a storefront
 * always has somewhere to put a product (D45).
 *
 * A product without variations is sent as one variant carrying the product's
 * own SKU, so a storefront handles every product the same way.
 *
 * Availability is advisory (contract §5.2). The binding check is at order
 * submission; a storefront that trusts this figure will oversell.
 *
 * Every money object on this frozen surface is the documented compatibility
 * adapter of contract §4.1: `amount` (flat Taka) alongside the legacy
 * `minor_units` and `decimal` keys, for the duration of the compatibility
 * period. Nothing behind {@see self::moneyPayload()} carries minor units.
 */
class StorefrontProductPayload
{
    public function __construct(
        protected ProductMediaStore $media,
        protected PartnerStockAvailability $stock,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function for(WebsiteProduct $selection, Website $website): array
    {
        $product = $selection->product;
        // One instant for both figures, so a window closing mid-build cannot
        // pair the promotion with no compare-at price (C4).
        $at = CarbonImmutable::now();
        $price = $selection->sellingPrice($at);
        $compareAt = $selection->promotionApplies($at) ? $selection->price : null;

        $availability = collect($this->stock->forProduct($product, $website->businessAccount))->keyBy('sku');

        $variants = $product->variants->where('is_active', true)->values();

        return [
            'id' => $product->public_id,
            'slug' => $product->slug,
            'sku' => $product->sku,
            'name' => $product->name,
            'short_description' => $product->short_description,
            // Plain text, as it has always been: a storefront that cannot show
            // formatting still reads every word.
            'description' => $selection->marketing_description ?? ProductDescription::text($product->description),
            // Additive: the same description as safe HTML — headings, lists,
            // tables, links — for a storefront that shows it formatted. The
            // Partner's own wording, when they wrote one, is plain text made
            // into paragraphs.
            'description_html' => $selection->marketing_description !== null
                ? SafeHtml::fromPlainText($selection->marketing_description)
                : ProductDescription::html($product->description),
            'promo_title' => $selection->promo_title,
            // Additive (C4): the window of the promotion in force, so a
            // storefront can show a flash deal's end. Null when none applies.
            'promotion' => $compareAt === null ? null : [
                'starts_at' => $selection->promotion_starts_at?->toIso8601String(),
                'ends_at' => $selection->promotion_ends_at?->toIso8601String(),
            ],
            'brand' => $product->brand === null ? null : [
                'id' => $product->brand->public_id,
                'name' => $product->brand->name,
                'slug' => $product->brand->slug,
            ],
            'categories' => [
                [
                    'id' => $product->category->public_id,
                    'slug' => $product->category->slug,
                    'name' => $product->category->name,
                ],
            ],
            // Position 1 is the listing image; the rest are the gallery. Each
            // URL comes from the disk the file was actually written to, so a
            // file stored before a move to R2 (or after one) still resolves.
            // `width`, `height` and `variant_id` are additive: the image's
            // own size when known, and the listed variation it shows, if any.
            'media' => $product->media
                ->sortBy('position')
                ->values()
                ->map(fn (ProductMedia $item) => [
                    'url' => $this->media->url($item->path, $item->disk),
                    'alt' => $item->alt_text,
                    'position' => $item->position,
                    'type' => $item->type,
                    'width' => $item->width,
                    'height' => $item->height,
                    'variant_id' => $item->product_variant_id === null
                        ? null
                        : $variants->firstWhere('id', $item->product_variant_id)?->public_id,
                ])
                ->all(),
            'variants' => $variants->isEmpty()
                ? [$this->variant($product->public_id, $product->sku, [], $price, $compareAt, $availability->get($product->sku))]
                : $variants->map(fn (ProductVariant $variant) => $this->variant(
                    $variant->public_id,
                    $variant->sku,
                    $variant->values
                        ->mapWithKeys(fn (ProductAttributeValue $value) => [$value->attribute->slug => $value->value])
                        ->all(),
                    $price,
                    $compareAt,
                    $availability->get($variant->sku),
                ))->all(),
            'min_order_quantity' => $product->min_order_quantity,
            'max_order_quantity' => $product->max_order_quantity,
            'is_featured' => $selection->is_featured,
            // Additive (D52): the partner's labels on it — "New arrival",
            // "Sale", their own — each with its colours, in their order.
            'labels' => $selection->labels->map(fn (WebsiteLabel $label) => $label->payload())->values()->all(),
            'display_order' => $selection->display_order,
            'seo' => [
                'title' => $product->meta_title ?? $product->name,
                'description' => $product->meta_description ?? $product->short_description,
                'canonical' => $website->origin() === null ? null : $website->origin().'/products/'.$product->slug,
            ],
            'published_at' => $selection->published_at?->toIso8601String(),
            'updated_at' => ($selection->updated_at->greaterThan($product->updated_at)
                ? $selection->updated_at
                : $product->updated_at)->toIso8601String(),
        ];
    }

    /**
     * @param  array<string, string>  $attributes
     * @param  array{sku: string, in_stock: bool, quantity: int, updated_at: string|null}|null  $availability
     * @return array<string, mixed>
     */
    protected function variant(
        string $id,
        string $sku,
        array $attributes,
        ?Money $price,
        ?Money $compareAt,
        ?array $availability,
    ): array {
        return [
            'id' => $id,
            'sku' => $sku,
            'attributes' => (object) $attributes,
            'price' => $this->moneyPayload($price),
            'compare_at_price' => $this->moneyPayload($compareAt),
            'availability' => [
                'in_stock' => $availability['in_stock'] ?? false,
                'quantity' => $availability['quantity'] ?? 0,
                'backorderable' => false,
            ],
        ];
    }

    /**
     * A money object as this frozen surface still sends it (contract §4.1's
     * minor-unit compatibility period): `Money::jsonSerialize()`'s own
     * `amount`/`currency`/`formatted`, plus the legacy `minor_units` and
     * `decimal` keys existing integrations still read. Exact — `amount`
     * always has two decimal places here, so ×100 never truncates anything
     * the ERP computed.
     *
     * @return array{amount: string, currency: string, formatted: string, minor_units: int, decimal: string}|null
     */
    protected function moneyPayload(?Money $money): ?array
    {
        if ($money === null) {
            return null;
        }

        $amount = $money->toDecimal();

        return [
            ...$money->jsonSerialize(),
            'minor_units' => (int) bcmul($amount, '100', 0),
            'decimal' => $amount,
        ];
    }
}
