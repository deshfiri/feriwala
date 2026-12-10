<?php

namespace App\Http\Middleware;

use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\Models\Supplier;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * A Supplier signing in with a password staff set for them changes it before
 * anything else: every page but the security page and signing out leads
 * there until they do. And a deactivated Supplier still holding a session is
 * signed out.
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

        // A deactivated account is signed out wherever it still had a session.
        if ($supplier instanceof Supplier && $supplier->status === SupplierStatus::Closed) {
            Auth::guard('supplier')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return redirect()->route('supplier.login')->withErrors(['email' => __('supplier.auth.deactivated')]);
        }

        if ($supplier instanceof Supplier
            && $supplier->must_change_password
            && ! $request->routeIs(...self::ALLOWED)) {
            return redirect()->route('supplier.security.edit')->with('warning', __('supplier.security.must_change'));
        }

        return $next($request);
    }
}
