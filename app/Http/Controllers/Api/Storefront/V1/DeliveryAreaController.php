<?php

namespace App\Http\Controllers\Api\Storefront\V1;

use App\Domain\Billing\Queries\DeliveryZoneList;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\DeliveryAreas;
use App\Domain\Website\Api\StorefrontError;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where a customer can have an order delivered (P2 H4, D46, contract §5.5): the
 * District → Area list, the zone each is in and what a zone costs.
 *
 * The same for every website: no account or website data is in it. A storefront
 * may keep it for an hour and reads it again when told (`website.updated`).
 * What it shows is only a guide — every quote and order is priced here.
 * `GET /delivery/areas` is the older division → district → upazila list, kept
 * for storefronts made before this one.
 */
class DeliveryAreaController extends StorefrontController
{
    public function __construct(
        protected DeliveryAreas $areas,
        protected AddressDirectory $directory,
        protected DeliveryZoneList $zones,
    ) {}

    /** The delivery zones and what each costs. */
    public function zones(): JsonResponse
    {
        return $this->kept(new JsonResponse($this->withLegacyMoney(['data' => $this->zones->all()])));
    }

    /** The districts, each with the zone its areas follow. */
    public function districts(): JsonResponse
    {
        return $this->kept(new JsonResponse(['data' => $this->directory->districts()]));
    }

    /** The areas of `?district=`, each with its own zone. */
    public function districtAreas(Request $request): JsonResponse
    {
        $district = $request->query('district');

        if (! is_string($district) || strlen($district) > 80) {
            return StorefrontError::respond($request, 422, 'validation_failed', 'district is not a district.', ['field' => 'district']);
        }

        $areas = $this->directory->areas($district);

        return $areas === null
            ? StorefrontError::respond($request, 404, 'not_found', 'No such district.')
            : $this->kept(new JsonResponse(['data' => $areas]));
    }

    protected function kept(JsonResponse $response): JsonResponse
    {
        $response->headers->set('Cache-Control', 'private, max-age=3600');

        return $response;
    }

    public function index(Request $request): JsonResponse
    {
        $parent = $request->query('parent');

        if ($parent !== null && (! is_string($parent) || strlen($parent) > 80)) {
            return StorefrontError::respond($request, 422, 'validation_failed', 'parent is not a delivery area.', ['field' => 'parent']);
        }

        $children = $this->areas->children($parent === '' ? null : $parent);

        if ($children === null) {
            return StorefrontError::respond($request, 404, 'not_found', 'No such delivery area.');
        }

        return $this->kept(new JsonResponse(['data' => $children]));
    }
}
