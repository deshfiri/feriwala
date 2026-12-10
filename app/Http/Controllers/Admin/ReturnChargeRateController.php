<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Order\ReturnChargeRate;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin → Settings → Payments: the return charge rate (D55), the share of an
 * order's original delivery charge a parcel coming back costs. Default 50%.
 * Behind the same permission as the payment gateway fee.
 */
class ReturnChargeRateController extends Controller
{
    public function update(Request $request, ReturnChargeRate $rate): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManageGateways($actor), 403);

        $validated = $request->validate([
            'percent' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.ReturnChargeRate::MAX_PERCENT],
        ]);

        $rate->configure($actor, (string) $validated['percent']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_outcome.rate.saved')]);

        return back();
    }
}
