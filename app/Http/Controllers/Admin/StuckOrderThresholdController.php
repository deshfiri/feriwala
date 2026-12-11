<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Order\StuckOrderThresholds;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * Admin → Settings → Payments: how many days an order may stand in one stage
 * before it is flagged as stuck (D58). Behind the same permission as the
 * delivery attempt limit beside it.
 */
class StuckOrderThresholdController extends Controller
{
    public function update(Request $request, StuckOrderThresholds $thresholds): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User && BillingSettingsPolicy::canManageGateways($actor), 403);

        $rules = [];

        foreach (array_keys(StuckOrderThresholds::DEFAULTS) as $stage) {
            $rules["days.{$stage}"] = ['required', 'integer', 'min:0', 'max:'.StuckOrderThresholds::CEILING];
        }

        $validated = $request->validate(['days' => ['required', 'array'], ...$rules]);

        $thresholds->configure($actor, array_map(intval(...), array_intersect_key($validated['days'], StuckOrderThresholds::DEFAULTS)));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('orders.stuck.settings.saved')]);

        return back();
    }
}
