<?php

namespace App\Http\Middleware;

use App\Domain\Supplier\Models\Supplier;
use App\Support\Navigation\PanelRestriction;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Supplier signing in with a password staff set for them changes it before
 * anything else: every page but the security page and signing out leads
 * there until they do. A closed account has no panel to protect: it goes on to the
 * screen that says so ({@see EnsurePanelIsOpen}, D148).
 */
class EnsureSupplierPasswordIsFresh
{
    /** Where a Supplier who owes a new password may still go. */
    protected const ALLOWED = [
        'supplier.security.edit',
        'supplier.security.password.update',
        'supplier.logout',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $supplier = $request->user('supplier');

        if ($supplier instanceof Supplier
            && $supplier->must_change_password
            && PanelRestriction::of($supplier) !== PanelRestriction::Closed
            && ! $request->routeIs(...self::ALLOWED)) {
            return redirect()->route('supplier.security.edit')->with('warning', __('supplier.security.must_change'));
        }

        return $next($request);
    }
}
