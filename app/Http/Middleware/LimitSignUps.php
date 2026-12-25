<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signing up and asking for a reset link, limited per address (§36).
 *
 * Both send a stranger's mailbox or phone a message on Banij's account, and
 * Fortify registers both routes without a limit of their own. Ten a minute
 * from one address is more than any person needs; a script that would send a
 * text to a thousand numbers is stopped at ten.
 */
class LimitSignUps
{
    /** @var list<string> */
    protected const ROUTES = ['register.store', 'password.email'];

    public function __construct(protected ThrottleRequests $throttle) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('POST') && $request->routeIs(...self::ROUTES)) {
            return $this->throttle->handle($request, $next, 'sign-up');
        }

        return $next($request);
    }
}
