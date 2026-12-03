<?php

namespace App\Http\Controllers;

use App\Domain\Location\Enums\BdLocationType;
use App\Domain\Location\Queries\AddressDirectory;
use App\Domain\Location\Queries\BdLocationChildren;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where an address is chosen from: the District → Area list every address form
 * uses (D46), and the older Division -> District -> Upazila -> Union lookups.
 *
 * Registered once under the `web` guard (`routes/web.php`) and once under
 * `auth:supplier` (`routes/supplier.php`) — the same controller class either
 * way, since reference data carries no owner to scope by.
 */
class LocationLookupController extends Controller
{
    public function __construct(
        protected BdLocationChildren $children,
        protected AddressDirectory $directory,
    ) {}

    /** The districts an address is chosen from (D46). */
    public function districts(): JsonResponse
    {
        return response()->json(['data' => $this->directory->districts()]);
    }

    /** The areas of one of them. */
    public function areas(Request $request): JsonResponse
    {
        $areas = $this->directory->areas($request->string('district')->toString());

        abort_if($areas === null, 404);

        return response()->json(['data' => $areas]);
    }

    public function divisions(): JsonResponse
    {
        return response()->json(['data' => $this->children->topLevel()]);
    }

    public function children(string $type, string $sourceId): JsonResponse
    {
        $parentType = BdLocationType::tryFrom($type);

        abort_if($parentType === null, 404);

        return response()->json(['data' => $this->children->childrenOf($parentType, $sourceId)]);
    }
}
