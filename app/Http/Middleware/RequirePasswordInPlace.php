<?php

namespace App\Http\Middleware;

use App\Support\Security\ConfirmInPlace;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;

/**
 * Laravel's password confirmation, asked over the page somebody is on where the
 * screen can do that ({@see ConfirmInPlace}).
 *
 * Bound in Laravel's place (AppServiceProvider), so every route that asks for a
 * password, Fortify's among them, does it this way without saying so.
 */
class RequirePasswordInPlace extends RequirePassword
{
    /**
     * @param  Request  $request
     * @param  string|null  $redirectToRoute
     * @param  string|int|null  $passwordTimeoutSeconds
     */
    public function handle($request, Closure $next, $redirectToRoute = null, $passwordTimeoutSeconds = null)
    {
        // A route's own time limit arrives as text.
        $within = $passwordTimeoutSeconds === null ? null : (int) $passwordTimeoutSeconds;

        if (ConfirmInPlace::offeredBy($request) && $this->shouldConfirmPassword($request, $within)) {
            return ConfirmInPlace::ask(ConfirmInPlace::USER);
        }

        return parent::handle($request, $next, $redirectToRoute, $passwordTimeoutSeconds);
    }
}
