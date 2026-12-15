<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Navigation\HomeRoute;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For the admin pages with no permission of their own: the overview and the
 * settings index show each person only what they may open, so a Partner got an
 * empty page. They are refused now, as everywhere else in the admin panel.
 */
class EnsurePlatformStaff
{
    public function __construct(
        protected HomeRoute $home,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user('web');

        abort_unless($user instanceof User, 403);

        if (SignInPortal::for($user) === SignInPortal::Admin) {
            return $next($request);
        }

        // Somebody who has left a business has neither, and "Dashboard" in
        // their menu still leads here: to their own page, not to a refusal
        // whose only way on is this address again.
        abort_if($user->businessAccount !== null, 403);

        return redirect()->to($this->home->urlFor($user));
    }
}
