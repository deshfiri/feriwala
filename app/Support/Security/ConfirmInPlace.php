<?php

namespace App\Support\Security;

use App\Http\Middleware\RequirePasswordInPlace;
use App\Http\Middleware\RequireSupplierPassword;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Asking "is it still you?" without losing the page somebody is on (D91).
 *
 * A Banij screen says with every request that it can ask. Where a password or
 * passkey is needed first, it is told so instead of being sent away: it draws
 * the confirmation page over the one they are on and, once they have confirmed,
 * sends the very same request again. What they typed and where they were is never lost
 * (resources/js/lib/confirm-in-place.ts).
 *
 * A page opened directly in the browser still gets the confirmation page.
 *
 * @see RequirePasswordInPlace staff and Partners
 * @see RequireSupplierPassword Vendors
 */
final class ConfirmInPlace
{
    public const HEADER = 'X-Confirm-In-Place';

    public const USER = 'user';

    public const SUPPLIER = 'supplier';

    public static function offeredBy(Request $request): bool
    {
        return $request->hasHeader(self::HEADER);
    }

    /**
     * @param  self::USER|self::SUPPLIER  $whose
     */
    public static function ask(string $whose): JsonResponse
    {
        return new JsonResponse(
            ['message' => __('Password confirmation required.')],
            Response::HTTP_LOCKED,
            [self::HEADER => $whose],
        );
    }

    /** Whether an answer is the question itself, not a failure to explain. */
    public static function isAsking(Response $response): bool
    {
        return $response->headers->has(self::HEADER);
    }

    /**
     * For an address where only some of what it does needs confirming, so the
     * route cannot ask for it.
     */
    public static function demand(Request $request): void
    {
        $answer = app(RequirePassword::class)->handle($request, fn () => null);

        if ($answer !== null) {
            throw new HttpResponseException($answer);
        }
    }
}
