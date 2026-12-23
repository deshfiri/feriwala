<?php

namespace App\Http\Controllers\Erp;

use App\Domain\Account\Actions\ChangeOwnerMobileByCode;
use App\Domain\Account\Actions\SaveBusinessSetup;
use App\Domain\Account\Actions\SavePersonalDetails;
use App\Domain\Account\Actions\SubmitApplication;
use App\Domain\Account\Actions\VerifyBusinessContact;
use App\Domain\Account\Data\BusinessSetup;
use App\Domain\Account\Data\PersonalDetails;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Account\PreferredDomainExtensions;
use App\Domain\Account\Queries\PreferredDomainCheck;
use App\Domain\Address\Models\SharedAddress;
use App\Domain\Location\AddressPlaceInput;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The partner's application, onboarding steps 5 to 7 (D39): personal details,
 * business setup, and the review they submit for verification.
 *
 * Each step is saved as it is completed, so the partner can leave and come
 * back, and go back to an earlier step until they submit. Validates and hands
 * over; the rules — paid first, editable until submitted — live in the actions.
 */
class OnboardingApplicationController extends Controller
{
    public function __construct(
        protected OnboardingApplication $application,
        protected Countries $countries,
        protected InternationalMobile $mobiles,
        protected PreferredDomainExtensions $extensions,
    ) {}

    public function details(Request $request): Response|RedirectResponse
    {
        [$owner, $account] = $this->context($request);

        if (($redirect = $this->unlessEditable($account)) !== null) {
            return $redirect;
        }

        $mobile = $this->mobiles->split($owner->mobile, (string) ($owner->country ?? 'BD'));

        return Inertia::render('onboarding/details', [
            'details' => [
                'legal_name' => $owner->name,
                'email' => $owner->email,
                'email_verified' => $owner->email_verified_at !== null,
                'mobile' => $owner->mobile,
                'mobile_country' => $mobile['country'] ?? ($owner->country ?? 'BD'),
                'mobile_number' => $mobile['national'] ?? $owner->mobile,
                'mobile_verified' => $owner->mobile_verified_at !== null,
                'country' => $owner->country ?? $this->countries->default(),
                'nationality' => $owner->nationality,
            ],
            'countries' => $this->countries->options(),
            'nationalities' => $this->nationalities(),
            'dialling_codes' => $this->mobiles->options(),
            'correction' => $this->correction($account, 'personal'),
        ]);
    }

    public function updateDetails(Request $request, SavePersonalDetails $save): RedirectResponse
    {
        [, $account] = $this->context($request);

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:255'],
            'country' => ['required', 'string', 'size:2', Rule::in($this->countries->codes())],
            'nationality' => ['required', 'string', 'size:2', Rule::in(array_keys($this->mobiles->codes()))],
        ]);

        try {
            $save->handle($account, new PersonalDetails(
                legalName: $validated['legal_name'],
                country: $validated['country'],
                nationality: $validated['nationality'],
            ));
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return to_route('onboarding.business.edit');
    }

    /**
     * A code to the owner's new mobile (D113). The number on the account does
     * not change until the code comes back.
     */
    public function sendOwnerMobileCode(Request $request, ChangeOwnerMobileByCode $change): JsonResponse
    {
        [$owner, $account] = $this->context($request);
        $this->assertEditable($account);
        $mobile = $this->mobileFrom($request);

        $this->refusedAsErrors(fn () => $change->sendCode($owner, $mobile));

        return new JsonResponse(['sent' => true, 'mobile' => $mobile]);
    }

    public function confirmOwnerMobile(Request $request, ChangeOwnerMobileByCode $change): RedirectResponse
    {
        [$owner, $account] = $this->context($request);
        $this->assertEditable($account);
        $mobile = $this->mobileFrom($request);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:12']])['code'];

        $this->refusedAsErrors(fn () => $change->confirm($account, $owner, $mobile, $code));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('onboarding.contact.mobile_changed')]);

        return back();
    }

    /** A code to a mobile of the business's own (D113). */
    public function sendBusinessMobileCode(Request $request, VerifyBusinessContact $verify): JsonResponse
    {
        [, $account] = $this->context($request);
        $this->assertEditable($account);
        $mobile = $this->mobileFrom($request);

        $this->refusedAsErrors(fn () => $verify->sendMobileCode($account, $mobile));

        return new JsonResponse(['sent' => true, 'mobile' => $mobile]);
    }

    public function confirmBusinessMobile(Request $request, VerifyBusinessContact $verify): JsonResponse
    {
        [, $account] = $this->context($request);
        $this->assertEditable($account);
        $mobile = $this->mobileFrom($request);
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:12']])['code'];

        $this->refusedAsErrors(fn () => $verify->confirmMobile($account, $mobile, $code));

        return new JsonResponse(['verified' => true, 'mobile' => $mobile]);
    }

    /** A link to an email of the business's own (D113). */
    public function sendBusinessEmailLink(Request $request, VerifyBusinessContact $verify): JsonResponse
    {
        [, $account] = $this->context($request);
        $this->assertEditable($account);
        $email = (string) $request->validate(['email' => ['required', 'email:rfc', 'max:191']])['email'];

        $this->refusedAsErrors(fn () => $verify->sendEmailLink($account, $email));

        return new JsonResponse(['sent' => true]);
    }

    /**
     * Whether the business email has been proved yet, for the page to ask while
     * it waits for the link to be opened.
     */
    public function businessContactState(Request $request): JsonResponse
    {
        [, $account] = $this->context($request);

        return new JsonResponse($this->proved($account));
    }

    public function business(Request $request): Response|RedirectResponse
    {
        [$owner, $account] = $this->context($request);

        if (($redirect = $this->unlessEditable($account)) !== null) {
            return $redirect;
        }

        if ($account->personal_details_completed_at === null) {
            return to_route('onboarding.details.edit');
        }

        $address = $this->application->businessAddress($account);
        $businessMobile = $this->mobiles->split($account->business_mobile, (string) ($owner->country ?? 'BD'));

        return Inertia::render('onboarding/business', [
            'business' => [
                // The account was named after its owner at registration; a name
                // the partner has not chosen yet is offered blank, not as theirs.
                'name' => $account->business_setup_completed_at === null ? '' : $account->name,
                'domain_name' => $account->preferred_domain_name ?? '',
                'domain_extension' => $account->preferred_domain_extension ?? ($this->extensions->enabled()[0] ?? '.com'),
                'use_personal_mobile' => $account->business_mobile === null,
                'mobile_country' => $businessMobile['country'] ?? ($owner->country ?? 'BD'),
                'mobile_number' => $businessMobile['national'] ?? '',
                'use_personal_email' => $account->business_email === null,
                'email' => $account->business_email ?? '',
                'has_address' => $address !== null,
                'address' => $address === null ? null : $this->bdAddress($address),
            ],
            'personal' => ['mobile' => $owner->mobile, 'email' => $owner->email],
            'proved' => $this->proved($account),
            'extensions' => $this->extensions->enabled(),
            'dialling_codes' => $this->mobiles->options(),
            'correction' => $this->correction($account, 'business', 'domain'),
        ]);
    }

    public function updateBusiness(Request $request, SaveBusinessSetup $save): RedirectResponse
    {
        [, $account] = $this->context($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'domain_name' => ['required', 'string', 'max:63'],
            'domain_extension' => ['required', 'string', 'max:24'],
            'use_personal_mobile' => ['required', 'boolean'],
            'mobile_country' => ['exclude_if:use_personal_mobile,true', 'required', 'string', 'size:2', Rule::in(array_keys($this->mobiles->codes()))],
            'mobile_number' => ['exclude_if:use_personal_mobile,true', 'required', 'string', 'max:20'],
            'use_personal_email' => ['required', 'boolean'],
            'email' => ['exclude_if:use_personal_email,true', 'required', 'email:rfc', 'max:191'],
            'has_address' => ['required', 'boolean'],
            ...AddressPlaceInput::rules(['exclude_unless:has_address,true']),
            'detailed_address' => ['exclude_unless:has_address,true', 'required', 'string', 'max:500'],
            'postcode' => ['exclude_unless:has_address,true', 'nullable', 'string', 'regex:/^\d{4}$/'],
        ]);

        $mobile = null;

        if (! $validated['use_personal_mobile']) {
            $mobile = $this->mobiles->normalise($validated['mobile_country'], $validated['mobile_number'])
                ?? throw ValidationException::withMessages(['mobile_number' => __('onboarding.refused.mobile_invalid')]);
        }

        try {
            $save->handle($account, new BusinessSetup(
                businessName: $validated['name'],
                domainName: $validated['domain_name'],
                domainExtension: $validated['domain_extension'],
                businessMobile: $mobile,
                businessEmail: $validated['use_personal_email'] ? null : $validated['email'],
                address: $validated['has_address'] ? [
                    ...app(AddressPlaceInput::class)->resolve($validated),
                    'detailed_address' => $validated['detailed_address'],
                    'postcode' => $validated['postcode'] ?? null,
                ] : null,
            ));
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return to_route('onboarding.review.show');
    }

    /**
     * Whether a preferred domain can be had (D113): valid, offered, not taken
     * on Banij and not registered, as its registry says.
     */
    public function checkDomain(Request $request, PreferredDomainCheck $check): JsonResponse
    {
        [, $account] = $this->context($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:63'],
            'extension' => ['required', 'string', 'max:24'],
        ]);

        return new JsonResponse([
            ...$check->check($account, $validated['name'], $validated['extension']),
            'disclaimer' => __('onboarding.business.domain_check_disclaimer'),
        ]);
    }

    public function review(Request $request): Response|RedirectResponse
    {
        [, $account] = $this->context($request);

        if (($redirect = $this->unlessEditable($account)) !== null) {
            return $redirect;
        }

        return Inertia::render('onboarding/review', [
            'application' => $this->application->summary($account),
        ]);
    }

    public function submit(Request $request, SubmitApplication $submit): RedirectResponse
    {
        [$owner, $account] = $this->context($request);

        $request->validate(['confirm' => ['accepted']]);

        try {
            $submit->handle($account, $owner);
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        }

        return to_route('onboarding.status');
    }

    /**
     * The business mobile and email that are proved, as stored.
     *
     * @return array{mobile: string|null, email: string|null}
     */
    protected function proved(BusinessAccount $account): array
    {
        return [
            'mobile' => $account->business_mobile_verified_at === null ? null : $account->business_mobile,
            'email' => $account->business_email_verified_at === null ? null : $account->business_email,
        ];
    }

    /** A mobile number from the form, in E.164. */
    protected function mobileFrom(Request $request): string
    {
        $validated = $request->validate([
            'mobile_country' => ['required', 'string', 'size:2', Rule::in(array_keys($this->mobiles->codes()))],
            'mobile_number' => ['required', 'string', 'max:20'],
        ]);

        return $this->mobiles->normalise($validated['mobile_country'], $validated['mobile_number'])
            ?? throw ValidationException::withMessages(['mobile_number' => __('onboarding.refused.mobile_invalid')]);
    }

    /** Only while the application can still be changed. */
    protected function assertEditable(BusinessAccount $account): void
    {
        $this->refusedAsErrors(fn () => $this->application->assertEditable($account));
    }

    /** A refusal said on the field it is about. */
    protected function refusedAsErrors(callable $work): void
    {
        try {
            $work();
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$refused->field => $refused->getMessage()]);
        } catch (ResendTooSoon $wait) {
            throw ValidationException::withMessages(['code' => $wait->getMessage()]);
        } catch (SmsEventSwitchedOff) {
            throw ValidationException::withMessages(['mobile_number' => __('onboarding.contact.sms_off')]);
        }
    }

    /**
     * @return array{0: User, 1: BusinessAccount}
     */
    protected function context(Request $request): array
    {
        $user = $request->user();
        abort_if(! $user instanceof User, 403);

        $account = $user->businessAccount;
        // Only the owner fills in the application (D23): it is about them.
        abort_if($account === null || $account->owner_id !== $user->id, 403);

        return [$user, $account];
    }

    /** Back to the status page when this step is not open — not paid yet, or already submitted. */
    protected function unlessEditable(BusinessAccount $account): ?RedirectResponse
    {
        try {
            $this->application->assertEditable($account);
        } catch (OnboardingRefused $refused) {
            Inertia::flash('toast', ['type' => 'info', 'message' => $refused->getMessage()]);

            return to_route('onboarding.status');
        }

        return null;
    }

    /**
     * What a reviewer asked to be corrected in these sections, if anything.
     *
     * @return array{feedback: string|null}|null
     */
    protected function correction(BusinessAccount $account, string ...$sections): ?array
    {
        $asked = array_intersect($sections, $account->correction_sections ?? []);

        return $asked === [] ? null : ['feedback' => $account->correction_feedback];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    protected function nationalities(): array
    {
        return array_values(array_map(
            fn (array $option) => ['value' => $option['value'], 'label' => preg_replace('/ \(\+\d+\)$/', '', $option['label']) ?? $option['label']],
            $this->mobiles->options(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    protected function bdAddress(SharedAddress $address): array
    {
        $option = fn (?BdLocation $location) => $location === null ? null : [
            'id' => $location->id,
            'source_id' => $location->source_id,
            'name_en' => $location->name_en,
            'name_bn' => $location->name_bn,
        ];

        return [
            'detailed_address' => $address->detailed_address,
            'postcode' => $address->postcode,
            'location' => [
                'division' => $option($address->division),
                'district' => $option($address->district),
                'upazila' => $option($address->upazila),
                'union' => $option($address->union),
                'area' => $address->area?->toOption(),
            ],
        ];
    }
}
