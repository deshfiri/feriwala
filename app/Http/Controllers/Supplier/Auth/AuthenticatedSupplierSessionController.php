<?php

namespace App\Http\Controllers\Supplier\Auth;

use App\Domain\Supplier\Enums\SupplierStatus;
use App\Domain\Supplier\SupplierLogin;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Supplier login/logout, entirely on the `supplier` guard (D25).
 *
 * `Auth::guard('supplier')->attempt()` only ever checks the `suppliers`
 * provider (`config/auth.php`) — a Client/Partner `User` row can never
 * satisfy this, and this action never touches the `web` guard's session key.
 */
class AuthenticatedSupplierSessionController extends Controller
{
    /**
     * The same Banij sign-in page the Client/Partner side uses, in its
     * Supplier mode: the form posts to `supplier.login.store` and the reset
     * link goes to the `suppliers` broker, so the guard boundary is unchanged
     * — only the screen is shared. There is no sign-up link, because Supplier
     * accounts are opened by Admin only.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/login', [
            'portal' => 'supplier',
            'canResetPassword' => true,
            'status' => $request->session()->get('status'),
        ]);
    }

    /**
     * A Supplier signs in with the email address or the mobile number on the
     * account. Failures are throttled exactly as the main sign-in is, and a
     * deactivated account is refused even with the right password.
     */
    public function store(Request $request, SupplierLogin $logins, LoginRateLimiter $throttle): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'max:255'],
            'password' => ['required', 'string'],
        ]);

        if ($throttle->tooManyAttempts($request)) {
            throw ValidationException::withMessages([
                'email' => __('auth.throttle', ['seconds' => $throttle->availableIn($request), 'minutes' => (int) ceil($throttle->availableIn($request) / 60)]),
            ]);
        }

        $supplier = $logins->find($validated['email']);

        if ($supplier === null || ! Hash::check($validated['password'], $supplier->password)) {
            $throttle->increment($request);

            throw ValidationException::withMessages(['email' => __('auth.failed')]);
        }

        if ($supplier->status === SupplierStatus::Closed) {
            throw ValidationException::withMessages(['email' => __('supplier.auth.deactivated')]);
        }

        $throttle->clear($request);

        Auth::guard('supplier')->login($supplier, $request->boolean('remember'));

        $request->session()->regenerate();

        return redirect()->intended(route('supplier.dashboard'));
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('supplier')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('supplier.login');
    }
}
