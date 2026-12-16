<?php

namespace App\Http\Responses;

use App\Domain\Learning\PrivateR2Videos;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * Plays a private learning video to somebody who may see it, a part at a time:
 * the browser asks for the next one by itself, and is never told where in
 * Cloudflare R2 the file is.
 */
final class PrivateVideo
{
    public static function play(Request $request, PrivateR2Videos $videos, string $key): Response
    {
        try {
            $part = $videos->part($key, $request->headers->get('Range'));
        } catch (Throwable $exception) {
            report($exception);
            abort(503);
        }

        $headers = [
            'Accept-Ranges' => 'bytes',
            'Cache-Control' => 'no-store, private',
            'X-Content-Type-Options' => 'nosniff',
            // Only Banij's own pages may play it.
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ];

        if ($part === null) {
            return new Response('', Response::HTTP_REQUESTED_RANGE_NOT_SATISFIABLE, $headers);
        }

        return new StreamedResponse($part['send'], Response::HTTP_PARTIAL_CONTENT, [
            ...$headers,
            'Content-Type' => $part['type'],
            'Content-Length' => (string) ($part['to'] - $part['from'] + 1),
            'Content-Range' => "bytes {$part['from']}-{$part['to']}/{$part['total']}",
        ]);
    }
}
