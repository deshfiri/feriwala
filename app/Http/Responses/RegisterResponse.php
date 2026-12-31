<?php

namespace App\Http\Responses;

use Illuminate\Http\JsonResponse;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * After the registration form: on to verifying the address (D152). There is no
 * account yet, so nobody is signed in.
 */
class RegisterResponse implements RegisterResponseContract
{
    public function toResponse($request): Response
    {
        return $request->wantsJson()
            ? new JsonResponse(['next' => 'verify_email'], Response::HTTP_ACCEPTED)
            : to_route('verification.show');
    }
}
