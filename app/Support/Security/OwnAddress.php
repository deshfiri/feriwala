<?php

namespace App\Support\Security;

/**
 * A link Banij sends someone, always on Banij's own address (APP_URL).
 *
 * Never on the host the request happened to name. A request sent to the
 * server with a stranger's host would otherwise mail a genuine reset link
 * pointing at the stranger's site, and its token with it.
 */
final class OwnAddress
{
    /** The path, as route(..., absolute: false) gives it, on APP_URL. */
    public static function for(string $path): string
    {
        return rtrim((string) config('app.url'), '/').'/'.ltrim($path, '/');
    }
}
