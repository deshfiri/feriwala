<?php

namespace App\Http\Controllers\Api\Mobile\V1\Websites;

use App\Domain\Website\Actions\ManageWebsiteCoupons;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteCoupon;
use App\Domain\Website\Queries\WebsiteCouponList;
use App\Domain\Website\Queries\WebsiteOverview;
use App\Http\Controllers\Api\Mobile\V1\MobileController;
use App\Http\Controllers\Api\Mobile\V1\Websites\Concerns\ResolvesOwnWebsite;
use App\Http\Requests\Mobile\Websites\SaveWebsiteCouponRequest;
use App\Http\Requests\Mobile\Websites\WebsiteCouponListRequest;
use App\Http\Resources\Mobile\Websites\WebsiteCouponResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

/**
 * The coupons a partner makes for their own website (D44), from the app. The
 * same list, rules and actions as the web panel.
 */
class WebsiteCouponController extends MobileController
{
    use ResolvesOwnWebsite;

    public function __construct(
        protected WebsiteOverview $overview,
        protected WebsiteCouponList $coupons,
        protected ManageWebsiteCoupons $manage,
    ) {}

    /**
     * List website coupons
     *
     * Every coupon of this website, newest first, not paged. `403` without the right to
     * manage the website, `404` once it is closed.
     */
    public function index(WebsiteCouponListRequest $request, string $website): AnonymousResourceCollection
    {
        $record = $this->managedWebsite($request, $website);

        return WebsiteCouponResource::collection($this->coupons->filtered(
            $record,
            $request->string('search')->toString() ?: null,
            $request->string('state')->toString() ?: null,
        ));
    }

    /**
     * Create a coupon
     *
     * Returns the coupon (`201`). `403` without the right to manage the website, `404`
     * once it is closed, `422` when the code is already used on this website.
     */
    public function store(SaveWebsiteCouponRequest $request, string $website): JsonResponse
    {
        $record = $this->managedWebsite($request, $website);

        $coupon = $this->attempt(fn () => $this->manage->create(
            $record,
            $this->person($request),
            $request->details($record, $this->coupons),
        ));

        return (new WebsiteCouponResource($this->rowFor($record, $coupon->public_id)))->response()->setStatusCode(201);
    }

    /**
     * Show a coupon
     *
     * `403` without the right to manage the website, `404` for another website's coupon.
     */
    public function show(Request $request, string $website, string $coupon): WebsiteCouponResource
    {
        return new WebsiteCouponResource($this->rowFor($this->managedWebsite($request, $website), $coupon));
    }

    /**
     * Update a coupon
     *
     * Replaces the whole coupon: send every field, because one left out goes back to its
     * default (`is_active` to true, a limit to none). Switch a coupon on or off with
     * `is_active`. Orders already placed keep their discount. Returns the coupon. `403`
     * without the right to manage the website, `404` for another website's coupon, `422`
     * when the code is already used on this website.
     */
    public function update(SaveWebsiteCouponRequest $request, string $website, string $coupon): WebsiteCouponResource
    {
        $record = $this->managedWebsite($request, $website);
        $chosen = $this->couponFor($record, $coupon);

        $this->attempt(fn () => $this->manage->update(
            $chosen,
            $this->person($request),
            $request->details($record, $this->coupons),
        ));

        return new WebsiteCouponResource($this->rowFor($record, $chosen->public_id));
    }

    /**
     * Delete a coupon
     *
     * Returns the id of the coupon deleted, with a message to show. Orders already placed
     * keep their discount. `403` without the right to manage the website, `404` for another
     * website's coupon, or one already deleted.
     */
    public function destroy(Request $request, string $website, string $coupon): JsonResponse
    {
        $chosen = $this->couponFor($this->managedWebsite($request, $website), $coupon);

        $this->attempt(fn () => $this->manage->remove($chosen, $this->person($request)));

        return new JsonResponse([
            'message' => __('website.coupons.flash.removed'),
            'data' => ['id' => $chosen->public_id],
        ]);
    }

    protected function managedWebsite(Request $request, string $website): Website
    {
        $record = $this->websiteFor($request, $website);

        Gate::authorize('manage', $record);

        return $record;
    }

    protected function couponFor(Website $website, string $coupon): WebsiteCoupon
    {
        /** @var WebsiteCoupon|null $record */
        $record = $website->coupons()->where('public_id', $coupon)->first();

        abort_if($record === null, 404);

        return $record;
    }

    /**
     * One coupon as the list shows it.
     *
     * @return array<string, mixed>
     */
    protected function rowFor(Website $website, string $coupon): array
    {
        $row = collect($this->coupons->for($website))->firstWhere('id', $coupon);

        abort_if($row === null, 404);

        return $row;
    }
}
