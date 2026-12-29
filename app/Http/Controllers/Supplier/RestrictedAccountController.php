<?php

namespace App\Http\Controllers\Supplier;

use App\Domain\Supplier\Models\Supplier;
use App\Http\Controllers\Controller;
use App\Support\Navigation\RestrictedPanel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * All a suspended or closed vendor sees of their panel (D147, D148), as a
 * partner does. Once the account is open again the same address leads to the
 * dashboard.
 */
class RestrictedAccountController extends Controller
{
    public function __invoke(Request $request, RestrictedPanel $restricted): Response|RedirectResponse
    {
        /** @var Supplier $supplier */
        $supplier = $request->user('supplier');
        $restriction = $restricted->for($supplier);

        if ($restriction === null) {
            return redirect()->route('supplier.dashboard');
        }

        return Inertia::render('supplier/account-restricted', [
            'restriction' => $restriction,
            'suspended_until' => $supplier->suspensionEndsAt()?->toIso8601String(),
            'business' => ['name' => $supplier->business_name, 'reference' => $supplier->reference],
            'verification_url' => $restricted->verificationUrl($supplier),
        ]);
    }
}
