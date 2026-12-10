<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Order\DeliveryAttemptLimit;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin → Settings → Payments: how many delivery attempts an order gets before
 * staff must refund or cancel it (D56). Behind the same permission as the
 * return charge rate.
 */
class DeliveryAttemptLimitController extends Controller
{
    public function update(Request $request, DeliveryAttemptLimit $limit): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManageGateways($actor), 403);

        $validated = $request->validate([
            'attempts' => ['required', 'integer', 'min:1', 'max:'.DeliveryAttemptLimit::CEILING],
        ]);

        $limit->configure($actor, (int) $validated['attempts']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('undelivered.limit.saved')]);

        return back();
    }
}
