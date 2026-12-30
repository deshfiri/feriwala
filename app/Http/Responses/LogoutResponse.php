<?php

namespace App\Http\Responses;

use App\Support\Security\SignInPortal;
use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing out returns each person to their own sign-in page. The bare address
 * cannot do it: that is the Partner's page for everybody.
 */
class LogoutResponse implements LogoutResponseContract
{
    public function toResponse($request): Response
    {
        return $request->wantsJson()
            ? new JsonResponse('', 204)
            : redirect()->route(SignInPortal::remembered($request)->loginRoute());
    }
}
