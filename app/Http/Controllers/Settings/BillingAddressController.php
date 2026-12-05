<?php

namespace App\Http\Controllers\Settings;

use App\Concerns\ResolvesBusinessAccount;
use App\Domain\Billing\Actions\CollectPayerAddress;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Billing address: the address every partner payment is made with,
 * on any gateway (see {@see CollectPayerAddress}).
 *
 * The same address a payment screen asks for when none is on file, and the one
 * the wholesale checkout keeps: changed here, it is what every later payment
 * uses. It is the account owner's, so only the owner changes it.
 */
class BillingAddressController extends Controller
{
    use ResolvesBusinessAccount;

    public function edit(Request $request, CollectPayerAddress $payerAddress): Response
    {
        $account = $this->businessAccountFor($request);

        return Inertia::render('settings/billing-address', [
            'address' => $payerAddress->current($account),
            'place' => $payerAddress->place($account),
            'complete' => ! $payerAddress->isNeeded($account),
            'can_edit' => $account->owner?->is($request->user()) === true,
        ]);
    }

    public function update(Request $request, CollectPayerAddress $payerAddress): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($account->owner?->is($request->user()) === true, 403, __('common.settings.billing_address.owner_only'));

        $payerAddress->save($account, $request->validate(CollectPayerAddress::rules(), [], CollectPayerAddress::attributes())['address']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.billing_address.saved')]);

        return to_route('subscription.billing-address.edit');
    }
}
