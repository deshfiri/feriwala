<?php

namespace App\Http\Controllers\Api\Mobile\V1\ContentLibrary;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Catalog\ProductEligibility;
use App\Domain\ContentLibrary\Queries\PartnerContentLibrary;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Requests\Mobile\ContentLibrary\ContentLibraryRequest;
use App\Http\Resources\Mobile\ContentLibrary\ContentLibraryProductResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The Partner's Content Library (D90), as on the web and through the same
 * {@see PartnerContentLibrary}. Read-only; a product the account may not use is
 * a `404`.
 */
class ContentLibraryController extends MobileController
{
    use ResolvesBusinessAccount;

    public const PER_PAGE = 24;

    public function __construct(
        protected PartnerContentLibrary $library,
        protected ProductEligibility $eligibility,
    ) {}

    /**
     * Content library
     *
     * The products this account may use that have content, the most recently
     * released first, 24 to a page. `search` matches the product's name or its
     * BPC number (`sku`). `facility_allowed` is `false`, and the list empty,
     * when the package lets the account use no products: hide the menu item then.
     *
     * @response array{data: list<array{slug: string, name: string, sku: string, category: string, image: array{url: string, alt: string|null}|null, latest_release: array{title: string, published_at: string}, releases_count: int}>, links: array<string, string|null>, meta: array<string, mixed>, facility_allowed: bool, filters: array{search: string|null}}
     */
    public function index(ContentLibraryRequest $request): AnonymousResourceCollection
    {
        $account = $this->businessAccountFor($request);
        $search = trim($request->string('search')->toString());

        return ContentLibraryProductResource::collection($this->library->products($account, $search, self::PER_PAGE))
            ->additional([
                'facility_allowed' => $this->eligibility->usableChannels($account) !== [],
                'filters' => ['search' => $search === '' ? null : $search],
            ]);
    }

    /**
     * A product's content
     *
     * Everything released for one product (`product` is its `slug`), newest
     * first: the first release is the latest. A release is a list of `blocks`,
     * to be shown in order. A block's `type` is one of:
     *
     * - `text`: `text`, plain, line breaks kept;
     * - `image`: `url`, `alt`, `caption`;
     * - `video`: `url` and `caption`. An uploaded file has a `mime_type`: play it.
     *   A link has none: show `embed_url` when it is set (YouTube, Vimeo), else open `url`;
     * - `link`: `url`, `label`, `description`.
     *
     * `404` for a product with no content, or one this account may not use.
     *
     * @response array{data: array{product: array{slug: string, name: string, sku: string, category: string, image: array{url: string, alt: string|null}|null}, releases: list<array{id: string, title: string, published_at: string, blocks: list<array{type: string, text?: string, url?: string, alt?: string|null, caption?: string|null, mime_type?: string|null, embed_url?: string|null, label?: string, description?: string|null}>}>}}
     */
    public function show(Request $request, string $product): JsonResponse
    {
        $record = $this->library->product($this->businessAccountFor($request), $product);

        abort_if($record === null, 404);

        return new JsonResponse(['data' => [
            'product' => ContentLibraryProductResource::summary($record),
            'releases' => $this->library->releasesOf($record),
        ]]);
    }
}
