<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Catalog\Models\Category;
use App\Domain\Website\Api\StorefrontCategoryPayload;
use App\Domain\Website\Api\StorefrontProductPayload;
use App\Domain\Website\Home\HomeSections;
use App\Domain\Website\Models\WebsiteProduct;
use App\Domain\Website\Queries\StorefrontHomeSections;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A storefront reading its home page sections (D52, additive to v1).
 *
 * Only the sections the partner has switched on and that have something in
 * them, in the partner's order. A product is the same object `GET /products`
 * returns and a category the same `GET /categories` returns, so a storefront
 * draws them with the cards it already has. `browse` is the product list
 * query a "View all" link can open, or null.
 */
class HomeController extends StorefrontController
{
    public function __construct(
        protected StorefrontHomeSections $sections,
        protected StorefrontProductPayload $products,
        protected StorefrontCategoryPayload $categories,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $website = $this->website($request);

        $sections = array_map(fn (array $section) => [
            'key' => $section['key'],
            'kind' => $section['kind'],
            'title' => $section['title'],
            'limit' => $section['limit'],
            'browse' => $section['browse'],
            ...($section['kind'] === HomeSections::CATEGORIES
                ? ['categories' => $section['categories']->map(fn (Category $category) => $this->categories->for($category))->values()->all()]
                : ['products' => $section['products']->map(fn (WebsiteProduct $selection) => $this->products->for($selection, $website))->values()->all()]),
        ], $this->sections->shown($website, ProductController::RELATIONS));

        return new JsonResponse($this->withLegacyMoney(['data' => ['sections' => $sections]]));
    }
}
