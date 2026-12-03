<?php

namespace App\Http\Resources\Mobile\Websites;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the categories the storefront's products bring with them.
 *
 * @property array<string, mixed> $resource
 */
class WebsiteCategoryResource extends JsonResource
{
    public static $wrap = 'data';

    /**
     * @return array{id: string, name: string, slug: string, position: int, is_active: bool, image_url: string|null, products_count: int}
     */
    public function toArray(Request $request): array
    {
        return [
            /** Public identifier (ULID). */
            'id' => $this->resource['id'],
            'name' => $this->resource['name'],
            'slug' => $this->resource['slug'],
            'position' => $this->resource['position'],
            'is_active' => $this->resource['is_active'],
            /** The picture the storefront shows for this category, or null. */
            'image_url' => $this->resource['image_url'] ?? null,
            'products_count' => $this->resource['products_count'],
        ];
    }
}
