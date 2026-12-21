<?php

namespace App\Http\Controllers\Supplier\Auth;

use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Http\Middleware\RequireSupplierPassword;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The confirm-password screen all panels share, answering for a Vendor
 * ({@see RequireSupplierPassword}).
 */
class ConfirmSupplierPasswordController extends Controller
{
    public function show(Request $request): Response|RedirectResponse
    {
        // Their session ran out here, and signing in again was the answer.
        if (RequireSupplierPassword::isConfirmed($request, $this->supplier($request))) {
            return redirect()->intended(route('supplier.security.edit'));
        }

        return Inertia::render('auth/confirm-password', ['portal' => 'supplier']);
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $supplier = $this->supplier($request);

        // One answer for a wrong password and an empty box, as Partners get.
        if (! Hash::check((string) $request->string('password'), $supplier->password)) {
            throw ValidationException::withMessages(['password' => __('auth.password')]);
        }

        RequireSupplierPassword::confirm($request, $supplier);

        // Asked over a page: it carries on with what was being done there.
        return $request->wantsJson()
            ? new JsonResponse('', 201)
            : redirect()->intended(route('supplier.security.edit'));
    }

    private function supplier(Request $request): Supplier
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');

        return $supplier;
    }
}
