<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Notes the sign-in page of somebody whose browser does not have it yet: people
 * who were already signed in when the pages were separated. Without it their
 * first session to run out would leave staff on the Partner's page, which
 * refuses them. Everybody else's is noted as they sign in.
 */
class RememberSignInPortal
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = SignInPortal::isRemembered($request) ? null : $request->user('web');

        if ($user instanceof User) {
            SignInPortal::behind($user)->remember();
        }

        return $next($request);
    }
}
