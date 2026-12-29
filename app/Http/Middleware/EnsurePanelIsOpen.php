<?php

namespace App\Http\Middleware;

use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Support\Navigation\RestrictedPanel;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shuts a panel to a partner or vendor whose account is suspended or closed
 * (D147, D148): every page leads to the one that says so, except what
 * {@see RestrictedPanel} leaves open.
 *
 * On the whole signed-in vendor group (`panel.open:supplier`), so a new vendor
 * page is shut without anybody having to remember it. The partner's pages have it
 * through {@see EnsureBusinessAccountIsActivated}; the few outside that gate
 * carry it themselves.
 */
class EnsurePanelIsOpen
{
    public function __construct(
        protected RestrictedPanel $restricted,
    ) {}

    public function handle(Request $request, Closure $next, string $guard = 'web'): Response
    {
        $holder = $request->user($guard);

        if ((! $holder instanceof User && ! $holder instanceof Supplier)
            || $this->restricted->for($holder) === null
            || $this->restricted->opens($request, $holder)) {
            return $next($request);
        }

        return $this->restricted->turnAway($request, $holder);
    }
}
