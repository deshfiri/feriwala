<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Policies\BillingSettingsPolicy;
use App\Domain\Billing\StorefrontPaymentHub;
use App\Domain\Website\Jobs\AnnouncePaymentMethodsChanged;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Money\Currency;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * The storefront payment hub's two settings (D41): the default gateway every
 * partner storefront's online payment goes through, and the switch that turns
 * the hub on. Behind the same permission as the gateways' own credentials.
 *
 * A change tells every storefront to read its site again, so "Online payment"
 * appears or disappears at checkout without a person touching the shop.
 */
class StorefrontPaymentHubController extends Controller
{
    public function update(Request $request, StorefrontPaymentHub $hub): RedirectResponse
    {
        $actor = $request->user();

        abort_unless($actor instanceof User && BillingSettingsPolicy::canManageGateways($actor), 403);

        $validated = $request->validate([
            'default_gateway' => ['nullable', 'string', 'max:40'],
            'enabled' => ['required', 'boolean'],
        ]);

        $offeredBefore = $hub->enabled() ? $hub->defaultGateway() : 'legacy';

        try {
            $default = $validated['default_gateway'] ?? null;

            if (is_string($default) && $default !== '' && $default !== $hub->chosenDefault()) {
                $hub->setDefault($actor, $default);
            }

            if ((bool) $validated['enabled'] !== $hub->enabled()) {
                $hub->setEnabled($actor, (bool) $validated['enabled']);
            }
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['payment_hub' => $refused->getMessage()]);
        }

        if (($hub->enabled() ? $hub->defaultGateway() : 'legacy') !== $offeredBefore) {
            AnnouncePaymentMethodsChanged::dispatch([Currency::BDT->value])->afterCommit();
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('payment_hub.saved')]);

        return back();
    }
}
