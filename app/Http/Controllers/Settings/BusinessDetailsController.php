<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Account\Actions\SaveBusinessAddress;
use App\Domain\Account\Actions\SaveBusinessContacts;
use App\Domain\Account\Actions\UpdateBusinessLogo;
use App\Domain\Location\PlaceBlock;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\PhoneInput;
use App\Support\Security\StaffVisit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

/**
 * The business's own mobile, email and address, kept up to date from the
 * profile page by whoever may change the business, the owner by default
 * (D165). Always the signed-in person's own business.
 *
 * Its name and what its KYC proved stay with staff. While the account is being
 * set up, its application is where these are changed.
 */
class BusinessDetailsController extends Controller
{
    public function update(
        Request $request,
        UpdateBusinessLogo $business,
        PlaceBlock $places,
        SaveBusinessContacts $saveContacts,
        SaveBusinessAddress $saveAddress,
    ): RedirectResponse {
        $user = $request->user('web');
        $account = $user instanceof User && $business->mayChange($user) ? $user->businessAccount : null;

        abort_if($account === null || $account->status->isOnboarding(), 403);

        PhoneInput::normalise($request, ['business_mobile' => 'business_mobile_country']);

        $validated = $request->validate([
            'business_mobile' => ['nullable', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'business_email' => ['nullable', 'email:rfc', 'max:191'],
        ], ['business_mobile.regex' => __('onboarding.refused.mobile_invalid')]);

        $place = $places->read($request->input('business_place'), 'business');
        $actor = StaffVisit::actor($request);

        DB::transaction(function () use ($actor, $account, $validated, $place, $saveContacts, $saveAddress): void {
            $saveContacts->handle($actor, $account, $validated['business_mobile'] ?? null, $validated['business_email'] ?? null);

            if ($place !== null) {
                $saveAddress->handle($actor, $account->refresh(), $place, null);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.profile.business.saved')]);

        return to_route('profile.edit');
    }
}
