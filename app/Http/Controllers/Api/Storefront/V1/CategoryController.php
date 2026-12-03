<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Catalog\CatalogImageStore;
use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Api\StorefrontError;
use App\Domain\Website\Queries\WebsiteCategories;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A storefront reading its categories (contract §5.1, P5-4, D45).
 *
 * Banij's own categories, the ones this website has a product on sale in, in
 * the catalogue's order. One it sells nothing from is a `404`.
 */
class CategoryController extends StorefrontController
{
    public function __construct(
        protected WebsiteCategories $categories,
        protected CatalogImageStore $images,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $page = $this->categories->shown($this->website($request))
            // A category is also new to the shop when a product of it goes on sale.
            ->when($request->filled('updated_since'), fn (Builder $query) => $query
                ->where(fn (Builder $since) => $since
                    ->where('updated_at', '>=', $request->date('updated_since'))
                    ->orWhere('published_at', '>=', $request->date('updated_since'))))
            ->orderBy('position')
            ->cursorPaginate($this->limit($request));

        return new JsonResponse($this->envelope(
            $page,
            collect($page->items())->map(fn (Category $category) => $this->category($category))->all(),
        ));
    }

    public function show(Request $request, string $category): JsonResponse
    {
        /** @var Category|null $record */
        $record = $this->categories->shown($this->website($request))
            ->where(fn (Builder $query) => $query->where('public_id', $category)->orWhere('slug', $category))
            ->first();

        if ($record === null) {
            return StorefrontError::respond($request, 404, 'not_found', 'No such category on this website.');
        }

        return new JsonResponse($this->category($record));
    }

    /**
     * @return array<string, mixed>
     */
    protected function category(Category $category): array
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
