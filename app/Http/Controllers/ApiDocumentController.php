<?php

namespace App\Http\Controllers;

use App\Providers\ApiServiceProvider;
use Dedoc\Scramble\CacheableGenerator;
use Dedoc\Scramble\Scramble;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/docs/{api}.json`: the OpenAPI document the deploy built
 * (`api-docs:build`), served as it is, or, when there is none, built now as
 * Scramble's own route would.
 *
 * A controller, not a closure: the live site caches its routes, and a closure
 * defined beside another on one line comes back from the route cache as the
 * wrong one (it answered "Target [Closure] is not instantiable").
 */
class ApiDocumentController extends Controller
{
    public function __invoke(Request $request, CacheableGenerator $generator): Response
    {
        $api = (string) $request->route('api');
        $path = ApiServiceProvider::builtDocumentPath($api);

        if (is_file($path)) {
            return response((string) file_get_contents($path), 200, ['Content-Type' => 'application/json']);
        }

        return response()->json($generator(Scramble::getGeneratorConfig(ApiServiceProvider::SCRAMBLE_APIS[$api])), options: JSON_PRETTY_PRINT);
    }
}
