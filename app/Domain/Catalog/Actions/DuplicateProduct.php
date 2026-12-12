<?php

namespace App\Domain\Catalog\Actions;

use App\Domain\Catalog\Exceptions\CatalogRefused;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\Models\ProductAttributeValue;
use App\Domain\Catalog\Models\ProductMedia;
use App\Domain\Catalog\Models\ProductPriceTier;
use App\Domain\Catalog\Models\ProductVariant;
use App\Domain\Catalog\Policies\CatalogPolicy;
use App\Domain\Storage\ManagedStorage;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Throwable;

/**
 * A new draft copied from an existing product (D66), for adding a product that
 * differs from one already in the catalogue by a colour or a price.
 *
 * Everything goes through the same actions a person would use by hand —
 * {@see ManageProducts}, {@see ManageVariants}, {@see SetPriceTiers},
 * {@see ManageProductMedia} — so
 * the copy is checked, audited and stored exactly like a product made from
 * scratch. It gets its own SKU, barcode and link; its photos are copied into
 * files of its own, so deleting one product's photo never takes the other's.
 *
 * Quantity pricing is copied for the whole product and for each variation,
 * when the person may set it. A table its own screen would refuse today — a
 * band left above a base price that was cut later — is left out rather than
 * copied into a price nobody would be charged.
 *
 * Not copied: what is decided per product after it exists — its lifecycle
 * (the copy starts as a draft), Vendors, stock, who may sell it, featuring and
 * related products.
 */
class DuplicateProduct
{
    public function __construct(
        protected ManageProducts $products,
        protected ManageVariants $variants,
        protected GenerateVariants $generator,
        protected SetPriceTiers $tiers,
        protected ManageProductMedia $media,
        protected ManagedStorage $storage,
        protected DatabaseManager $database,
    ) {}

    public function handle(User $actor, Product $source): Product
    {
        CatalogPolicy::authorize(CatalogPolicy::canCreate($actor), 'You may not create products.');

        $source->loadMissing(['category', 'brand', 'variants.values', 'media']);

        $copy = $this->database->transaction(function () use ($actor, $source) {
            $copy = $this->products->create($actor, $this->productAttributes($source));

            foreach ($source->variants->sortBy('sort_order') as $variant) {
                $this->copyVariant($actor, $copy, $variant);
            }

            if (CatalogPolicy::canEdit($actor)) {
                $this->copyTiers($actor, $source, $copy);
            }

            return $copy;
        });

        $this->copyMedia($actor, $source, $copy->refresh());

        return $copy;
    }

    /**
     * @return array<string, mixed>
     */
    protected function productAttributes(Product $source): array
    {
        $decimal = fn (?Money $money): ?string => $money?->toDecimal();

        return [
            'name' => Str::limit(__('catalog.products.copy_name', ['name' => $source->name]), 160, ''),
            // Blank: the copy is given a SKU, a barcode and a link of its own.
            'sku' => '',
            'barcode' => '',
            'short_description' => $source->short_description,
            'description' => $source->description,
            'category_id' => $source->category->public_id,
            'brand_id' => $source->brand?->public_id,
            'base_cost' => $decimal($source->base_cost),
            'wholesale_pricing_method' => $source->wholesale_pricing_method->value,
            'wholesale_markup_percentage' => $source->wholesale_markup_percentage,
            'wholesale_price' => $decimal($source->wholesale_price),
            'min_order_quantity' => $source->min_order_quantity,
            'max_order_quantity' => $source->max_order_quantity,
            'suggested_selling_price' => $decimal($source->suggested_selling_price),
            'minimum_selling_price' => $decimal($source->minimum_selling_price),
            'maximum_selling_price' => $decimal($source->maximum_selling_price),
            'meta_title' => $source->meta_title,
            'meta_description' => $source->meta_description,
            'meta_keywords' => $source->meta_keywords,
            'mpn' => $source->mpn,
            'item_condition' => $source->item_condition->value,
            ...$this->logistics($source),
        ];
    }

    protected function copyVariant(User $actor, Product $copy, ProductVariant $variant): void
    {
        /** @var list<ProductAttributeValue> $values */
        $values = $variant->values->sortBy('pivot.product_attribute_id')->values()->all();

        $this->variants->create($actor, $copy, [
            'sku' => $this->generator->skuFor($copy, $values),
            'values' => array_map(fn (ProductAttributeValue $value) => $value->public_id, $values),
            'base_cost' => $variant->base_cost?->toDecimal(),
            'wholesale_pricing_method' => $variant->wholesale_pricing_method->value,
            'wholesale_markup_percentage' => $variant->wholesale_markup_percentage,
            'wholesale_price' => $variant->wholesale_price?->toDecimal(),
            'is_active' => $variant->is_active,
            ...$this->logistics($variant),
        ]);
    }

    /**
     * Each quantity pricing table, on the copy's matching variation.
     */
    protected function copyTiers(User $actor, Product $source, Product $copy): void
    {
        $variantFor = $copy->variants()->get()->keyBy('combination_key');
        $sourceKeys = $source->variants->pluck('combination_key', 'id');

        $tables = ProductPriceTier::query()
            ->where('product_id', $source->id)
            ->orderBy('min_quantity')
            ->get()
            ->groupBy(fn (ProductPriceTier $tier) => (string) $tier->product_variant_id);

        foreach ($tables as $sourceVariantId => $bands) {
            $variant = null;

            if ($sourceVariantId !== '') {
                $variant = $variantFor->get($sourceKeys->get((int) $sourceVariantId));

                if (! $variant instanceof ProductVariant) {
                    continue;
                }
            }

            try {
                $this->tiers->handle($actor, $copy, $variant, $bands->map(fn (ProductPriceTier $tier) => [
                    'min_quantity' => $tier->min_quantity,
                    'unit_price' => $tier->unit_price->toDecimal(),
                ])->values()->all());
            } catch (CatalogRefused) {
                continue;
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function logistics(Product|ProductVariant $from): array
    {
        $fields = [];

        foreach ([
            'net_weight_grams', 'shipping_weight_grams', 'length_cm', 'width_cm', 'height_cm',
            'ships_by_box', 'pieces_per_box', 'box_weight_grams', 'box_length_cm', 'box_width_cm',
            'box_height_cm', 'is_fragile',
        ] as $field) {
            $fields[$field] = $from->getAttribute($field);
        }

        return $fields;
    }

    /**
     * Each photo and video written again as the copy's own file, in the same
     * order, on the same variation. One that cannot be read is skipped rather
     * than failing a copy that is already saved.
     */
    protected function copyMedia(User $actor, Product $source, Product $copy): void
    {
        $variantFor = $copy->variants()->pluck('public_id', 'combination_key');
        $sourceKeys = $source->variants->pluck('combination_key', 'id');

        foreach ($source->media->sortBy('position') as $item) {
            /** @var ProductMedia $item */
            $temporary = (string) tempnam(sys_get_temp_dir(), 'banij-copy-');

            try {
                $bytes = $this->storage->resolveNamedDisk($item->disk)->get($item->path);

                if ($bytes === null) {
                    continue;
                }

                file_put_contents($temporary, $bytes);

                $variantKey = $item->product_variant_id === null ? null : $sourceKeys->get($item->product_variant_id);

                $this->media->add(
                    $actor,
                    $copy,
                    new UploadedFile($temporary, basename($item->path), $item->mime_type, UPLOAD_ERR_OK, true),
                    $item->alt_text,
                    $variantKey === null ? null : $variantFor->get($variantKey),
                );
            } catch (Throwable $failure) {
                report($failure);
            } finally {
                @unlink($temporary);
            }
        }
    }
}
