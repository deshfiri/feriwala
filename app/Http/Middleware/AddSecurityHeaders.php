<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers every answer carries (§36), unless it set its own.
 *
 * - No other site may show a Banij page inside a frame of its own, where a
 *   hidden button could be clicked through it. Banij's own frames (a document
 *   viewer, a private video) are the same site and still open.
 * - A file is read as the type it is sent as, never guessed into a script.
 * - Another site is told where a visitor came from by origin only, never by
 *   the full address with its ids and codes.
 * - Once a browser has seen Banij over HTTPS it asks for nothing else, so a
 *   network cannot quietly hand it a plain-HTTP copy.
 */
class AddSecurityHeaders
{
    /** A year, in seconds. */
    public const HSTS_SECONDS = 31536000;

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = $response->headers;

        if (! $headers->has('X-Frame-Options') && ! str_contains((string) $headers->get('Content-Security-Policy'), 'frame-ancestors')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        if (! $headers->has('X-Content-Type-Options')) {
            $headers->set('X-Content-Type-Options', 'nosniff');
        }

        if (! $headers->has('Referrer-Policy')) {
            $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        }

        if (app()->isProduction() && str_starts_with((string) config('app.url'), 'https://') && ! $headers->has('Strict-Transport-Security')) {
            $headers->set('Strict-Transport-Security', 'max-age='.self::HSTS_SECONDS);
        }

        return $response;
    }
}
