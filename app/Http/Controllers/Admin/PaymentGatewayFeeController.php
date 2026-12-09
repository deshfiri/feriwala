<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\PaymentGatewayFee;
use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin → Settings → Payments: the payment gateway fee (D54) — its rate, and
 * who covers it on Banij Hub balance top-ups. Behind the same permission as
 * the gateways themselves.
 *
 * Who covers it on a storefront's online orders is each Partner's own choice,
 * in their storefront's settings, never set here.
 */
class PaymentGatewayFeeController extends Controller
{
    public function update(Request $request, PaymentGatewayFee $fee): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManageGateways($actor), 403);

        $validated = $request->validate([
            // A percentage to the hundredth, 0 to 20.
            'percent' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:'.PaymentGatewayFee::MAX_PERCENT],
            'topup_partner_pays' => ['required', 'boolean'],
        ]);

        $fee->configure($actor, (string) $validated['percent'], (bool) $validated['topup_partner_pays']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payments.gateway_fee.saved')]);

        return back();
    }
}
