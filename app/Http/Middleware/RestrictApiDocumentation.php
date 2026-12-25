<?php

namespace App\Http\Middleware;

use App\Providers\ApiServiceProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may open the API documentation (`/docs/{api}`, `/docs/{api}.json`).
 *
 * The APIs listed in `scramble.public_apis` are open to anyone: the mobile API's
 * documentation is read by the app's own developer, who has no staff login. It
 * describes addresses, never data, and every address still wants its token. The
 * rest stays as before: open locally, and elsewhere to whoever `viewApiDocs`
 * lets in (a Super Admin or System Administrator, or anyone with `scramble.public`).
 */
class RestrictApiDocumentation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->environment('local')
            || in_array($this->documentFor($request), (array) config('scramble.public_apis'), true)
            || Gate::allows('viewApiDocs')) {
            return $next($request);
        }

        abort(403);
    }

    /**
     * The documented API whose page (`/docs/mobile`) or document
     * (`/docs/mobile.json`) this is. Null for anything else, Scramble's own
     * viewer (`/docs/mobile/scramble`) included: it builds the document on every
     * visit, so it stays staff-only.
     */
    protected function documentFor(Request $request): ?string
    {
        if (preg_match('#^docs/([a-z]+)(?:\.json)?$#', $request->path(), $match) !== 1) {
            return null;
        }

        return array_key_exists($match[1], ApiServiceProvider::DOCUMENTS) ? $match[1] : null;
    }
}
