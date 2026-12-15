<?php

namespace App\Http\Controllers\Supplier\Auth;

use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Support\Security\PasswordPolicy;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Completing a Supplier password reset, against the `suppliers` broker only
 * (D25). Never touches `App\Models\User` or the `users` broker.
 */
class NewSupplierPasswordController extends Controller
{
    public function create(Request $request): Response
    {
        return Inertia::render('auth/reset-password', [
            'portal' => 'supplier',
            'passwordRules' => PasswordPolicy::hint(),
            'email' => $request->string('email'),
            'token' => $request->route('token'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'token' => ['required'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', Rules\Password::default(), 'confirmed'],
        ]);

        $status = Password::broker('suppliers')->reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (Supplier $supplier, string $password) {
                // Relies on the model's `hashed` cast (Supplier::casts()),
                // matching the convention CreateNewUser already uses for
                // Client/Partner identities.
                // A password the Supplier chose themselves: no change is owed.
                $supplier->forceFill([
                    'password' => $password,
                    'remember_token' => Str::random(60),
                    'must_change_password' => false,
                    'password_changed_at' => now(),
                ])->save();

                event(new PasswordReset($supplier));
            },
        );

        // Never the broker's own reason: "no user with that email address"
        // would tell anybody with a made-up link who is a Vendor (§31.3).
        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages(['email' => __(Password::INVALID_TOKEN)]);
        }

        return redirect()->route('supplier.login')->with('status', __($status));
    }
}
