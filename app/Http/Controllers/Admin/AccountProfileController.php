<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\SaveBusinessAddressByStaff;
use App\Domain\Account\Actions\SaveBusinessSetup;
use App\Domain\Account\Actions\SavePersonalDetails;
use App\Domain\Account\Actions\UpdatePartnerDetailsByStaff;
use App\Domain\Account\Actions\VerifyContactManually;
use App\Domain\Account\Data\BusinessSetup;
use App\Domain\Account\Data\PersonalDetails;
use App\Domain\Account\Data\StaffEdit;
use App\Domain\Account\Enums\Gender;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Kyc\Actions\CorrectKycIssuingCountry;
use App\Domain\Kyc\Actions\UploadKycDocumentOnBehalf;
use App\Domain\Kyc\Exceptions\KycUploadRefused;
use App\Domain\Kyc\Queries\SubmittedKyc;
use App\Domain\Location\AddressPlaceInput;
use App\Domain\Location\PlaceBlock;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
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
 * The account page's one "Edit details" pop-up (D128): every part of a
 * partner's details changed in one go, with one reason.
 *
 * Nothing new happens to the records here. Each part goes through the action
 * that already owns it — the owner's details through
 * {@see UpdatePartnerDetailsByStaff}, the application through
 * {@see SavePersonalDetails} and {@see SaveBusinessSetup} while the account is
 * being set up (D117, D120), the issuing country through
 * {@see CorrectKycIssuingCountry} — so each keeps its own checks and its own audit
 * entry. All of them run in one transaction: one refused part keeps every
 * other part as it was. Only the parts the pop-up says were changed are
 * sent through; a part left alone is never touched.
 *
 * The account type, packages, payments and verification are not here: they
 * keep their own dialogs and workflows.
 */
class AccountProfileController extends Controller
{
    /** The pop-up's parts, as it names them. */
    public const SECTIONS = ['personal', 'contact', 'identity', 'business', 'domain'];

    public function __construct(protected Countries $countries) {}

    public function update(
        Request $request,
        BusinessAccount $account,
        SavePersonalDetails $savePersonal,
        SaveBusinessSetup $saveBusiness,
        UpdatePartnerDetailsByStaff $updateOwner,
        VerifyContactManually $verify,
        CorrectKycIssuingCountry $issuingCountry,
        SaveBusinessAddressByStaff $saveAddress,
        PlaceBlock $places,
        SubmittedKyc $submittedKyc,
        UploadKycDocumentOnBehalf $kycOnBehalf,
    ): RedirectResponse {
        Gate::authorize('manageIdentity', $account);

        $owner = $account->owner ?? abort(404);
        $onboarding = $account->status->isOnboarding();

        // A business's own mobile and email, and the domain, are part of the
        // application: Banij changes them only while it is being set up.
        $allowed = $onboarding ? self::SECTIONS : array_values(array_diff(self::SECTIONS, ['domain']));

        $request->validate([
            'sections' => ['required', 'array', 'min:1'],
            'sections.*' => ['string', Rule::in($allowed)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        /** @var list<string> $sections */
        $sections = array_values(array_unique($request->input('sections')));
        $has = fn (string $section): bool => in_array($section, $sections, true);

        if ($has('business') && $onboarding) {
            PhoneInput::normalise($request, ['business_mobile' => 'business_mobile_country']);
        }

        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:1000'],
            ...($has('personal') ? [
                'legal_name' => ['required', 'string', 'min:2', 'max:255'],
                'country' => ['required', 'string', 'size:2', Rule::in($this->countries->codes())],
                'date_of_birth' => ['nullable', 'date', 'before:today', 'after:1900-01-01'],
                'gender' => ['nullable', Rule::in(Gender::values())],
            ] : []),
            ...($has('contact') ? [
                'email' => ['required', 'string', 'email', 'max:255'],
                'mobile' => ['required', 'string', 'max:20'],
                'mobile_country' => ['nullable', 'string', 'size:2'],
                'verify_email' => ['sometimes', 'boolean'],
                'verify_mobile' => ['sometimes', 'boolean'],
            ] : []),
            ...($has('identity') ? [
                'issuing_country' => ['required', 'string', 'size:2'],
            ] : []),
            ...($has('business') ? [
                'business_name' => ['required', 'string', 'min:2', $onboarding ? 'max:160' : 'max:255'],
            ] : []),
            ...($has('business') && $onboarding ? [
                'use_personal_mobile' => ['required', 'boolean'],
                'business_mobile' => ['exclude_if:use_personal_mobile,true', 'required', 'string', 'regex:/^\+[1-9][0-9]{7,14}$/'],
                'use_personal_email' => ['required', 'boolean'],
                'business_email' => ['exclude_if:use_personal_email,true', 'required', 'email:rfc', 'max:191'],
            ] : []),
            // The business address, in the Banij format, whatever the
            // account's status (D130); left empty, it stays as it is.
            ...($has('business') ? [
                'has_address' => ['sometimes', 'boolean'],
                ...AddressPlaceInput::rules(['exclude_unless:has_address,true']),
                'detailed_address' => ['exclude_unless:has_address,true', 'required', 'string', 'max:500'],
                'postcode' => ['exclude_unless:has_address,true', 'nullable', 'string', 'regex:/^\d{4}$/'],
            ] : []),
            ...($has('domain') ? [
                'domain_name' => ['required', 'string', 'max:63'],
                'domain_extension' => ['required', 'string', 'max:24'],
            ] : []),
        ], ['business_mobile.regex' => __('onboarding.refused.mobile_invalid')]);

        // Vouching for a sign-in contact by hand is its own permission (D120).
        foreach (['email', 'mobile'] as $channel) {
            if ($onboarding && $has('contact') && $request->boolean('verify_'.$channel)) {
                Gate::authorize('verifyContactChannel', [$account, $channel]);
            }
        }

        // The owner's home, in the Banij format, while editing their own details (D133).
        $home = $has('personal') ? $places->read($request->input('home_place'), 'home') : null;

        // A missing KYC number typed in here goes into their KYC (D133): only
        // what was typed, each to the place the round asks it, and only while
        // the round is still open.
        $kycValues = $this->kycValues($request, $submittedKyc->targetsForPartner($account));

        /** @var User $actor */
        $actor = $request->user();
        $staff = new StaffEdit($actor, $validated['reason']);
        $was = ['email' => $owner->email, 'mobile' => $owner->mobile];

        DB::transaction(function () use ($request, $account, $onboarding, $has, $validated, $staff, $was, $savePersonal, $saveBusiness, $updateOwner, $verify, $issuingCountry, $saveAddress, $home, $kycValues, $kycOnBehalf): void {
            // While being set up, the application's own saves first, so the
            // fields Banij fixes are no longer asked of the partner (D117).
            if ($onboarding && $has('personal')) {
                $this->refusals(fn () => $savePersonal->handle($account, new PersonalDetails(
                    legalName: $validated['legal_name'],
                    country: $validated['country'],
                    nationality: (string) $account->owner->nationality,
                ), $staff), ['legal_name' => 'legal_name', 'country' => 'country', 'mobile' => 'mobile']);
            }

            if ($onboarding && ($has('business') || $has('domain'))) {
                $account->refresh();

                $this->refusals(fn () => $saveBusiness->handle($account, new BusinessSetup(
                    businessName: $has('business') ? $validated['business_name'] : $account->name,
                    domainName: $has('domain') ? $validated['domain_name'] : (string) $account->preferred_domain_name,
                    domainExtension: $has('domain') ? $validated['domain_extension'] : (string) $account->preferred_domain_extension,
                    businessMobile: $has('business') ? ($validated['use_personal_mobile'] ? null : $validated['business_mobile']) : $account->business_mobile,
                    businessEmail: $has('business') ? ($validated['use_personal_email'] ? null : $validated['business_email']) : $account->business_email,
                    address: $has('business') && ($validated['has_address'] ?? false) ? [
                        ...app(AddressPlaceInput::class)->resolve($validated),
                        'detailed_address' => $validated['detailed_address'],
                        'postcode' => $validated['postcode'] ?? null,
                    ] : null,
                ), $staff), [
                    'domain_name' => 'domain_name',
                    'domain_extension' => 'domain_extension',
                    'mobile_number' => 'business_mobile',
                    'email' => 'business_email',
                ]);
            }

            // The owner's details: what was changed, the rest as it now stands.
            if ($has('personal') || $has('contact') || ($has('business') && ! $onboarding)) {
                $account->refresh();
                $owner = $account->owner()->firstOrFail();

                $this->renamed(fn () => $updateOwner->handle($staff->by, $account, [
                    'business_name' => $has('business') && ! $onboarding ? $validated['business_name'] : $account->name,
                    'name' => $has('personal') ? $validated['legal_name'] : $owner->name,
                    'email' => $has('contact') ? $validated['email'] : $owner->email,
                    'mobile' => $has('contact') ? $validated['mobile'] : $owner->mobile,
                    'mobile_country' => $has('contact') ? ($validated['mobile_country'] ?? null) : null,
                    'date_of_birth' => $has('personal') ? ($validated['date_of_birth'] ?? null) : $owner->getRawOriginal('date_of_birth'),
                    'gender' => $has('personal') ? ($validated['gender'] ?? null) : $owner->gender,
                    'country' => $has('personal') ? $validated['country'] : $owner->country,
                    'nationality' => $owner->nationality,
                    'reason' => $staff->reason,
                ]));
            }

            // An active account's business address (D130); while being set
            // up, the application's own save above keeps it.
            if (! $onboarding && $has('business') && ($validated['has_address'] ?? false)) {
                $saveAddress->handle($staff->by, $account->refresh(), [
                    ...app(AddressPlaceInput::class)->resolve($validated),
                    'detailed_address' => $validated['detailed_address'],
                    'postcode' => $validated['postcode'] ?? null,
                ], $staff->reason);
            }

            if ($home !== null) {
                $saveAddress->handle($staff->by, $account->refresh(), $home, $staff->reason, ClientAddressType::Residential);
            }

            if ($kycValues !== []) {
                try {
                    $kycOnBehalf->forPartnerMany($account->refresh(), $staff->by, [], $staff->reason, values: array_column($kycValues, 'value', 'target'));
                } catch (InvalidArgumentException $refused) {
                    // Told against the field the round refused, or the first one typed.
                    $byTarget = array_column($kycValues, 'field', 'target');
                    $field = $refused instanceof KycUploadRefused ? ($byTarget[$refused->target] ?? $kycValues[0]['field']) : $kycValues[0]['field'];

                    throw ValidationException::withMessages(['kyc.'.$field => $refused->getMessage()]);
                }
            }

            // A sign-in contact Banij changed while setting up counts as
            // verified, as in the application edit (D120); one still
            // unverified is verified when Banij says so.
            if ($onboarding && $has('contact')) {
                $owner = $account->owner()->firstOrFail();

                foreach (['email' => 'email_verified_at', 'mobile' => 'mobile_verified_at'] as $channel => $column) {
                    $vouched = $owner->{$channel} !== $was[$channel] || $request->boolean('verify_'.$channel);

                    if ($vouched && $owner->{$column} === null && Gate::allows('verifyContactChannel', [$account, $channel])) {
                        $verify->handle($staff->by, $owner, $channel, $staff->reason);
                    }
                }
            }

            if ($has('identity')) {
                try {
                    $issuingCountry->handle($account->refresh(), strtoupper((string) $validated['issuing_country']), $staff->by, $staff->reason);
                } catch (InvalidArgumentException $refused) {
                    throw ValidationException::withMessages(['issuing_country' => $refused->getMessage()]);
                }
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('account.profile_edit.saved')]);

        return back();
    }

    /**
     * The KYC numbers typed into the pop-up, each with its place in the round.
     *
     * @param  array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string, dob: string|null}>, document: string|null}  $round
     * @return list<array{field: string, target: string, value: string}>
     *
     * @throws ValidationException
     */
    protected function kycValues(Request $request, array $round): array
    {
        $typed = [];

        foreach (SubmittedKyc::CARD_FIELDS as $field) {
            $value = trim((string) $request->input('kyc.'.$field, ''));

            if ($value === '') {
                continue;
            }

            if (mb_strlen($value) > 255) {
                throw ValidationException::withMessages(['kyc.'.$field => __('validation.max.string', ['attribute' => $field, 'max' => 255])]);
            }

            $target = $this->kycTarget($request, $round, $field);

            if (! $round['open'] || $target === null) {
                throw ValidationException::withMessages(['kyc.'.$field => __('kyc.manage.locked')]);
            }

            $typed[] = ['field' => $field, 'target' => $target, 'value' => $value];
        }

        return $typed;
    }

    /**
     * Where one field goes: an identity number and its date of birth under
     * the document chosen (National ID, Passport or Driving Licence), the rest
     * where the round asks them.
     *
     * @param  array{open: bool, targets: array<string, string>, documents: list<array{key: string, name: string, number_label: string, number: string, dob: string|null}>, document: string|null}  $round
     */
    protected function kycTarget(Request $request, array $round, string $field): ?string
    {
        if (in_array($field, ['id_number', 'date_of_birth'], true)) {
            $identity = SubmittedKyc::identityTargets($round, $request->input('kyc.id_document'));

            return $identity[$field === 'id_number' ? 'number' : 'dob'] ?? null;
        }

        return $round['targets'][$field] ?? null;
    }

    /**
     * An application save refused, told against the pop-up's own field.
     *
     * @param  Closure(): mixed  $save
     * @param  array<string, string>  $fields  the action's field name => the pop-up's
     */
    protected function refusals(Closure $save, array $fields): void
    {
        try {
            $save();
        } catch (OnboardingRefused $refused) {
            throw ValidationException::withMessages([$fields[$refused->field] ?? 'reason' => $refused->getMessage()]);
        }
    }

    /**
     * The owner's edit says `name` for the legal name; the pop-up says
     * `legal_name`, as the application does.
     *
     * @param  Closure(): mixed  $update
     */
    protected function renamed(Closure $update): void
    {
        try {
            $update();
        } catch (ValidationException $invalid) {
            $errors = [];

            foreach ($invalid->errors() as $field => $messages) {
                $errors[$field === 'name' ? 'legal_name' : $field] = $messages;
            }

            throw ValidationException::withMessages($errors);
        } catch (InvalidArgumentException $refused) {
            throw ValidationException::withMessages(['reason' => $refused->getMessage()]);
        }
    }
}
