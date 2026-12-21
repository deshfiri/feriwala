<?php

namespace App\Http\Middleware;

use App\Domain\Supplier\Models\Supplier;
use App\Support\Security\ConfirmInPlace;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Confirm your password", for a Vendor.
 *
 * Laravel's `RequirePassword` keeps one answer for the whole browser session,
 * and a Vendor can share theirs with a Partner or a member of staff (D25). This
 * one notes whose password it was, and which: staff who open a Vendor's panel
 * have confirmed nothing there and cannot add a passkey of their own to it, and
 * once the password changes, no session that knew only the old one can either.
 */
class RequireSupplierPassword
{
    private const SESSION_KEY = 'supplier.password_confirmed';

    public function handle(Request $request, Closure $next): Response
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        // The password staff handed over is replaced first. That form asks for
        // it itself, and nothing else is on the page until it is done.
        $owesPassword = $supplier->must_change_password && $request->routeIs('supplier.security.edit');

        if ($owesPassword || self::isConfirmed($request, $supplier)) {
            return $next($request);
        }

        if (ConfirmInPlace::offeredBy($request)) {
            return ConfirmInPlace::ask(ConfirmInPlace::SUPPLIER);
        }

        return $request->expectsJson()
            ? new JsonResponse(['message' => __('Password confirmation required.')], 423)
            : redirect()->guest(route('supplier.password.confirm'));
    }

    /**
     * Signing in counts: the password, or a passkey, was given just now.
     */
    public static function confirm(Request $request, Supplier $supplier): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'supplier' => $supplier->id,
            'password' => self::fingerprint($supplier),
            'at' => now()->getTimestamp(),
        ]);
    }

    public static function isConfirmed(Request $request, Supplier $supplier): bool
    {
        $confirmed = $request->session()->get(self::SESSION_KEY);

        return is_array($confirmed)
            && $confirmed['supplier'] === $supplier->id
            && hash_equals($confirmed['password'], self::fingerprint($supplier))
            && now()->getTimestamp() - $confirmed['at'] < (int) config('auth.password_timeout', 10800);
    }

    /**
     * When staff come or go: what a Vendor typed here was not for them.
     */
    public static function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    private static function fingerprint(Supplier $supplier): string
    {
        return hash_hmac('sha256', $supplier->password, (string) config('app.key'));
    }
}
