<?php

namespace App\Http\Resources\Mobile\ContentLibrary;

use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One product in the Content Library list, with its newest release, as
 * {@see PartnerContentLibrary::products()} gives it.
 *
 * @property Product $resource
 */
class ContentLibraryProductResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $product = $this->resource;

        return [
            ...self::summary($product),
            /** The newest release: show its title and date on the card. */
            'latest_release' => [
                'title' => (string) $product->getAttribute('latest_release_title'),
                'published_at' => $product->getAttribute('latest_release_at')->toIso8601String(),
            ],
            'releases_count' => (int) $product->getAttribute('releases_count'),
        ];
    }

    /**
     * What a product is, the same on the list and on its own page.
     *
     * @return array{slug: string, name: string, sku: string, category: string, image: array{url: string, alt: string|null}|null}
     */
    public static function summary(Product $product): array
    {
        $image = $product->media->first();

        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'sku' => $product->sku,
            'category' => $product->category->name,
            'image' => $image === null ? null : [
                'url' => app(ProductMediaStore::class)->url($image->path, $image->disk),
                'alt' => $image->alt_text,
            ],
        ];
    }
}
