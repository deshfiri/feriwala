<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\SaveBusinessSetup;
use App\Domain\Account\Actions\SavePersonalDetails;
use App\Domain\Account\Actions\UpdatePartnerDetailsByStaff;
use App\Domain\Account\Data\BusinessSetup;
use App\Domain\Account\Data\PersonalDetails;
use App\Domain\Account\Data\StaffEdit;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Kyc\Actions\CorrectKycIssuingCountry;
use App\Domain\Kyc\Actions\SaveTypedKycNumbers;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Location\AddressPlaceInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use App\Support\Localization\PhoneInput;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use InvalidArgumentException;

/**
 * Banij correcting a partner's application on their behalf (D117, D120):
 * every field of it. The personal details with the sign-in mobile and email
 * and the country that issued the identity document, the business with its
 * own mobile, email, address and trade licence number (D164), the preferred
 * domain.
 * Each goes through the partner's own save, to the same records, so nothing
 * is copied; each needs a reason and is audited as the staff member's. A
 * business mobile or email Banij enters needs no code: Banij vouches for it,
 * on record (D120). The sign-in mobile and email go through the account
 * page's own edit ({@see UpdatePartnerDetailsByStaff}), unique as ever. One
 * Banij changes is not verified until the partner, or Banij from the account
 * page, verifies it (D163).
 */
class ApplicationEditController extends Controller
{
    public function __construct(
        protected OnboardingApplication $application,
        protected Countries $countries,
        protected InternationalMobile $mobiles,
    ) {}

    public function personal(Request $request, BusinessAccount $account, SavePersonalDetails $save, UpdatePartnerDetailsByStaff $signIn, CorrectKycIssuingCountry $issuingCountry): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:255'],
            'country' => ['required', 'string', 'size:2', Rule::in($this->countries->codes())],
            // Not asked in Banij's edit (Project Owner, 2026-12-24): kept as the partner gave it.
            'nationality' => ['nullable', 'string', 'size:2', Rule::in(array_keys($this->mobiles->codes()))],
            'email' => ['required', 'string', 'email', 'max:255'],
            'mobile' => ['required', 'string', 'max:20'],
            'mobile_country' => ['nullable', 'string', 'size:2'],
            // Only once documents were sent: the country that issued them (D120).
            'issuing_country' => ['nullable', 'string', 'size:2'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $staff = $this->staff($request, $validated['reason']);

        return $this->saved(fn () => DB::transaction(function () use ($account, $save, $signIn, $issuingCountry, $validated, $staff): BusinessAccount {
            $saved = $save->handle($account, new PersonalDetails(
                legalName: $validated['legal_name'],
                country: $validated['country'],
                nationality: $validated['nationality'] ?? '',
            ), $staff);

            $owner = $saved->owner()->firstOrFail();

            // Only the sign-in mobile and email are new here: the rest is
            // passed through as it now stands, so nothing else moves.
            $signIn->handle($staff->by, $saved, [
                'business_name' => $saved->name,
                'name' => $owner->name,
                'email' => $validated['email'],
                'mobile' => $validated['mobile'],
                'mobile_country' => $validated['mobile_country'] ?? null,
                'date_of_birth' => $owner->getRawOriginal('date_of_birth'),
                'gender' => $owner->gender,
                'country' => $owner->country,
                'nationality' => $owner->nationality,
                'reason' => $staff->reason,
            ]);

            if (filled($validated['issuing_country'] ?? null)) {
                try {
                    $issuingCountry->handle($saved, (string) $validated['issuing_country'], $staff->by, $staff->reason);
                } catch (InvalidArgumentException $refused) {
                    throw ValidationException::withMessages(['issuing_country' => $refused->getMessage()]);
                }
            }

            return $saved;
        }));
    }

    public function business(Request $request, BusinessAccount $account, SaveBusinessSetup $save, SubmittedKyc $submitted, SaveTypedKycNumbers $saveNumbers): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        // A country and a number from the phone field, read into E.164.
        PhoneInput::normalise($request, ['mobile' => 'mobile_country']);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'use_personal_mobile' => ['required', 'boolean'],
            'mobile' => ['exclude_if:use_personal_mobile,true', 'required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
            'use_personal_email' => ['required', 'boolean'],
            'email' => ['exclude_if:use_personal_email,true', 'required', 'email:rfc', 'max:191'],
            'has_address' => ['required', 'boolean'],
            ...AddressPlaceInput::rules(['exclude_unless:has_address,true']),
            'detailed_address' => ['exclude_unless:has_address,true', 'required', 'string', 'max:500'],
            'postcode' => ['exclude_unless:has_address,true', 'nullable', 'string', 'regex:/^\d{4}$/'],
            'reason' => ['required', 'string', 'max:1000'],
        ], ['mobile.regex' => __('onboarding.refused.mobile_invalid')]);

        // Left empty, the number stays as it is.
        $typed = SubmittedKyc::typed(
            $submitted->targetsForPartner($account),
            ['trade_licence_number' => $request->input('kyc.trade_licence_number')],
            null,
        );
        $staff = $this->staff($request, $validated['reason']);

        return $this->saved(fn () => DB::transaction(function () use ($account, $save, $saveNumbers, $typed, $validated, $staff): BusinessAccount {
            $saved = $save->handle($account, new BusinessSetup(
                businessName: $validated['name'],
                businessMobile: $validated['use_personal_mobile'] ? null : $validated['mobile'],
                businessEmail: $validated['use_personal_email'] ? null : $validated['email'],
                address: $validated['has_address'] ? [
                    ...app(AddressPlaceInput::class)->resolve($validated),
                    'detailed_address' => $validated['detailed_address'],
                    'postcode' => $validated['postcode'] ?? null,
                ] : null,
            ), $staff);

            $saveNumbers->handle($staff->by, $saved, $typed, $staff->reason);

            return $saved;
        }));
    }

    public function domain(Request $request, BusinessAccount $account, SaveBusinessSetup $save): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'domain_name' => ['required', 'string', 'max:63'],
            'domain_extension' => ['required', 'string', 'max:24'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        // Everything else as it stands: the domain is all this changes.
        return $this->saved(fn () => $save->handle($account, new BusinessSetup(
            businessName: $account->name,
            businessMobile: $account->business_mobile,
            businessEmail: $account->business_email,
            address: null,
            domainName: $validated['domain_name'],
            domainExtension: $validated['domain_extension'],
        ), $this->staff($request, $validated['reason'])));
    }

    protected function staff(Request $request, string $reason): StaffEdit
    {
        /** @var User $user */
        $user = $request->user();

        return new StaffEdit($user, $reason);
    }

    /**
     * @param  Closure(): BusinessAccount  $save
     */
    protected function saved(Closure $save): RedirectResponse
    {
        try {
            $save();
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('activation.edit.saved')]);

        return back();
    }
}
