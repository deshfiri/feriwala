<?php

namespace App\Http\Controllers\Erp;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Catalog\Models\Product;
use App\Domain\Catalog\ProductMediaStore;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The Partner's Content Library (D90): the Products that have content, newest
 * release first, and one Product's releases. Read-only; staff write content in
 * the admin panel. A Product the account may not see is a 404, as in the
 * catalogue.
 */
class ContentLibraryController extends Controller
{
    use ResolvesBusinessAccount;

    public function __construct(
        protected PartnerContentLibrary $library,
        protected ProductMediaStore $media,
    ) {}

    public function index(Request $request): Response
    {
        $search = trim($request->string('search')->toString());

        $products = $this->library->products(
            $this->businessAccountFor($request),
            $search,
            CatalogController::perPage($request),
        );

        $products->through(fn (Product $product) => [
            ...$this->summary($product),
            'latest_title' => $product->getAttribute('latest_release_title'),
            'latest_at' => $product->getAttribute('latest_release_at')->toIso8601String(),
            'releases_count' => (int) $product->getAttribute('releases_count'),
        ]);

        return Inertia::render('content-library/index', [
            'products' => $products,
            'filters' => ['search' => $search],
        ]);
    }

    public function show(Request $request, string $product): Response
    {
        $record = $this->library->product($this->businessAccountFor($request), $product);

        abort_if($record === null, 404);

        return Inertia::render('content-library/show', [
            'product' => $this->summary($record),
            'releases' => $this->library->releasesOf($record),
        ]);
    }

    /**
     * @return array{slug: string, name: string, bpc: string, category: string, image: string|null}
     */
    protected function summary(Product $product): array
    {
        $image = $product->media->first();

        return [
            'slug' => $product->slug,
            'name' => $product->name,
            'bpc' => $product->sku,
            'category' => $product->category->name,
            'image' => $image === null ? null : $this->media->url($image->path),
        ];
    }
}
