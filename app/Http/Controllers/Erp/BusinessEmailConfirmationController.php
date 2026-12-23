<?php

namespace App\Http\Controllers\Erp;

use App\Domain\Account\Actions\VerifyBusinessContact;
use App\Domain\Account\Models\BusinessAccount;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;

/**
 * The link that proves a business email (D113), opened from the email, signed
 * in or not: often on a phone that is not. It only proves the address it was
 * sent to, for the account it was sent for, while that account is still being
 * set up.
 */
class BusinessEmailConfirmationController extends Controller
{
    public function __invoke(Request $request, VerifyBusinessContact $verify): RedirectResponse
    {
        // Named in the signed query, never in the path (no route carries an account).
        $business = BusinessAccount::query()->where('public_id', (string) $request->query('business', ''))->firstOrFail();
        $email = (string) $request->query('email', '');

        abort_unless($business->status->isOnboarding() && filter_var($email, FILTER_VALIDATE_EMAIL) !== false, 404);

        $verify->confirmEmail($business, $email);

        if ($request->user()?->is($business->owner)) {
            Inertia::flash('toast', ['type' => 'success', 'message' => __('onboarding.contact.email_proved')]);

            return to_route('onboarding.business.edit');
        }

        return to_route('login')->with('status', __('onboarding.contact.email_proved_sign_in'));
    }
}
