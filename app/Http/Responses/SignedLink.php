<?php

namespace App\Http\Responses;

use App\Integrations\Payment\GatewayNavigation;
use Illuminate\Http\RedirectResponse;

/**
 * Sends somebody on to a file kept elsewhere, through a link signed for this one
 * look: the browser does not keep the answer, and the file's host is not told
 * which page they came from.
 *
 * For a file the browser opens by itself: a picture, a video, a link. Never for
 * an Inertia visit, and never for a payment ({@see GatewayNavigation}).
 */
final class SignedLink
{
    public static function open(string $url): RedirectResponse
    {
        return new RedirectResponse($url, 302, [
            'Cache-Control' => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
