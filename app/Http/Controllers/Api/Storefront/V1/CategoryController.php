<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Api\StorefrontCategoryPayload;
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
        protected StorefrontCategoryPayload $payload,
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
            collect($page->items())->map(fn (Category $category) => $this->payload->for($category))->all(),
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

        return new JsonResponse($this->payload->for($record));
    }
}
