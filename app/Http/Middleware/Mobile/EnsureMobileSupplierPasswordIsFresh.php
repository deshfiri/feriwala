<?php

namespace App\Http\Middleware\Mobile;

use App\Domain\Supplier\Models\Supplier;
use App\Http\Middleware\EnsureSupplierPasswordIsFresh;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The app's counterpart of {@see EnsureSupplierPasswordIsFresh}.
 *
 * A Vendor signed in with a password staff set, or one staff asked to change,
 * changes it before anything else, in the app as in the panel. Until then
 * every call but reading who is signed in, changing the password and signing
 * out answers `403` with `password_change_required`.
 */
class EnsureMobileSupplierPasswordIsFresh
{
    /** Where a Vendor who owes a new password may still go. */
    protected const ALLOWED = [
        'mobile.v1.supplier.auth.me',
        'mobile.v1.supplier.auth.logout',
        'mobile.v1.supplier.security.password.update',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $supplier = $request->user();

        if ($supplier instanceof Supplier
            && $supplier->must_change_password
            && ! $request->routeIs(...self::ALLOWED)) {
            return new JsonResponse([
                'code' => 'password_change_required',
                'message' => __('supplier.security.must_change'),
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
