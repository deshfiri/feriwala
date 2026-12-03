<?php

namespace App\Http\Middleware\Storefront;

use App\Domain\StoreUpdate\Actions\HearFromStore;
use App\Domain\Website\Models\Website;
use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Notes which version a store runs, from the header it sends with every signed
 * call (D49). A fault here never costs the store its answer.
 */
class RecordStorefrontVersion
{
    public const HEADER = 'X-Banij-Storefront-Version';

    public function __construct(protected HearFromStore $hear, protected ExceptionHandler $errors) {}

    public function handle(Request $request, Closure $next): Response
    {
        $website = $request->attributes->get(LogStorefrontRequest::WEBSITE);
        $version = $request->header(self::HEADER);

        if ($website instanceof Website && is_string($version)) {
            try {
                $this->hear->runs($website, $version);
            } catch (Throwable $fault) {
                $this->errors->report($fault);
            }
        }

        return $next($request);
    }
}
