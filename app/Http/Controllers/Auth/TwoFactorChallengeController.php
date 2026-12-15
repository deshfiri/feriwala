<?php

namespace App\Http\Controllers\Auth;

use App\Support\Security\SignInPortal;
use Illuminate\Http\Exceptions\HttpResponseException;
use Laravel\Fortify\Contracts\TwoFactorChallengeViewResponse;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\Http\Requests\TwoFactorLoginRequest;

/**
 * Fortify's second-factor step, for somebody whose sign-in ran out before they
 * entered the code: back to the page they started on. Fortify itself only knows
 * the Partner's, which refuses staff.
 */
class TwoFactorChallengeController extends TwoFactorAuthenticatedSessionController
{
    public function create(TwoFactorLoginRequest $request): TwoFactorChallengeViewResponse
    {
        if (! $request->hasChallengedUser()) {
            throw new HttpResponseException(
                redirect()->route(SignInPortal::remembered($request)->loginRoute()),
            );
        }

        return parent::create($request);
    }
}
