<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Order\ReturnChargeRate;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use App\Support\Money\DecimalAmount;
use App\Support\Money\Rules\DecimalAmountRule;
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
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManage($actor), 403);

        $validated = $request->validate([
            // A share of the delivery charge, or one fixed amount (D55, amended 2026-12-14).
            'mode' => ['required', 'in:'.implode(',', ReturnChargeRate::MODES)],
            'percent' => ['required_if:mode,percent', 'nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:'.ReturnChargeRate::MAX_PERCENT],
            'amount' => ['required_if:mode,fixed', 'nullable', 'string', new DecimalAmountRule],
        ]);

        $rate->configure(
            $actor,
            $validated['mode'],
            isset($validated['percent']) ? (string) $validated['percent'] : null,
            isset($validated['amount']) ? DecimalAmount::parse((string) $validated['amount'], Currency::base()) : null,
        );

        Inertia::flash('toast', ['type' => 'success', 'message' => __('delivery_outcome.rate.saved')]);

        return back();
    }
}
