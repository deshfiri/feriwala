<?php

namespace App\Http\Controllers\Api\Mobile\V1\Websites;

use App\Domain\Website\Queries\WebsiteCatalogue;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Websites\Concerns\ResolvesOwnWebsite;
use App\Http\Resources\Mobile\Websites\WebsiteCategoryResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The categories of a storefront: Banij's own, brought by the products on it.
 * Read only; nobody arranges them per shop (D45).
 */
class WebsiteCategoryController extends MobileController
{
    use ResolvesOwnWebsite;

    public function __construct(
        protected WebsiteOverview $overview,
        protected WebsiteCatalogue $catalogue,
    ) {}

    /**
     * List website categories
     *
     * The categories of the storefront's products, in the catalogue's order, with how
     * many products each holds. `403` without the right to manage the website.
     */
    public function index(Request $request, string $website): AnonymousResourceCollection
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        return WebsiteCategoryResource::collection($this->catalogue->categories($record));
    }
}
