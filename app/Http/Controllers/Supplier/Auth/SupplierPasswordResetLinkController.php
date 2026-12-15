<?php

namespace App\Http\Controllers\Supplier\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Requesting a Supplier password reset link, against the `suppliers` broker
 * and `supplier_password_reset_tokens` table only (D25, `config/auth.php`).
 */
class SupplierPasswordResetLinkController extends Controller
{
    /**
     * The one forgot-password screen all three panels share, posting here.
     */
    public function create(Request $request): Response
    {
        return Inertia::render('auth/forgot-password', [
            'portal' => 'supplier',
            'status' => $request->session()->get('status'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate(['email' => ['required', 'email']]);

        // The same answer whether or not the address has an account (§31.3), as
        // on the Partner's page: the form must not say who is a vendor.
        Password::broker('suppliers')->sendResetLink($request->only('email'));

        return back()->with('status', __(Password::RESET_LINK_SENT));
    }
}
