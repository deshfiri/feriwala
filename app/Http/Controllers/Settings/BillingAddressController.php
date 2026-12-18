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

    /**
     * Where a payment sent the person to add the address, and goes back to
     * once it is saved (owner, 2026-12-18). Named, never a free URL.
     *
     * @var array<string, string>
     */
    public const RETURNS = ['wallet' => 'wallet.show', 'add_money' => 'wallet.top-up.create'];

    public function edit(Request $request, CollectPayerAddress $payerAddress): Response
    {
        $account = $this->businessAccountFor($request);

        return Inertia::render('settings/billing-address', [
            'address' => $payerAddress->current($account),
            'place' => $payerAddress->place($account),
            'complete' => ! $payerAddress->isNeeded($account),
            'can_edit' => $account->owner?->is($request->user()) === true,
            // Sent here by Pay now or Add money: the form opens, and saving goes back.
            'then' => $this->then($request),
        ]);
    }

    public function update(Request $request, CollectPayerAddress $payerAddress): RedirectResponse
    {
        $account = $this->businessAccountFor($request);

        abort_unless($account->owner?->is($request->user()) === true, 403, __('common.settings.billing_address.owner_only'));

        $payerAddress->save($account, $request->validate(CollectPayerAddress::rules(), [], CollectPayerAddress::attributes())['address']);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.billing_address.saved')]);

        $then = $this->then($request);

        return $then === null ? to_route('subscription.billing-address.edit') : to_route(self::RETURNS[$then]);
    }

    /** The page to go back to, when it is one Banij knows. */
    protected function then(Request $request): ?string
    {
        $then = $request->string('then')->toString();

        return array_key_exists($then, self::RETURNS) ? $then : null;
    }
}
