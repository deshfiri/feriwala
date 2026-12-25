<?php

namespace App\Http\Controllers;

use App\Support\Localization\InterfaceLines;
use Illuminate\Http\JsonResponse;

/**
 * The lines of the interface at an address that names their version, so a
 * browser keeps them for a year and fetches them once per release
 * (`LinesOutsidePage`). The same for everyone: no session, no cookie.
 */
class InterfaceLinesController extends Controller
{
    public function __invoke(string $key): JsonResponse
    {
        $locale = InterfaceLines::localeOfKey($key);

        abort_if($locale === null, 404);

        return response()
            ->json(InterfaceLines::for($locale))
            ->header('Cache-Control', 'public, max-age=31536000, immutable');
    }
}
