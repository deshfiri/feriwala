<?php

namespace App\Domain\Website\Api;

use App\Domain\Catalog\CatalogImageStore;
use App\Domain\Catalog\Models\Category;

/**
 * One category as a storefront reads it (contract §5.1, D45): the same object
 * from `GET /categories` and from the home page's featured categories (D52).
 */
class StorefrontCategoryPayload
{
    public function __construct(protected CatalogImageStore $images) {}

    /**
     * @return array<string, mixed>
     */
    public function for(Category $category): array
    {
        return [
            'id' => $category->public_id,
            'slug' => $category->slug,
            'name' => $category->name,
            'position' => (int) $category->getAttribute('position'),
            // Additive (v1): the category's picture, or null.
            'image_url' => $this->images->url($category->image_path),
            // Additive (v1): the category above it, or null.
            'parent' => $category->parent === null ? null : [
                'id' => $category->parent->public_id,
                'slug' => $category->parent->slug,
                'name' => $category->parent->name,
            ],
            'updated_at' => $category->updated_at?->toIso8601String(),
        ];
    }
}
