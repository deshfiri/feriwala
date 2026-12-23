<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Account\Actions\SaveBusinessSetup;
use App\Domain\Account\Actions\SavePersonalDetails;
use App\Domain\Account\Data\BusinessSetup;
use App\Domain\Account\Data\PersonalDetails;
use App\Domain\Account\Data\StaffEdit;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Location\AddressPlaceInput;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * Banij correcting a partner's application on their behalf (D117): the
 * personal details, the business name and address, the preferred domain.
 * Each goes through the partner's own save, to the same records, so nothing
 * is copied; each needs a reason and is audited as the staff member's.
 *
 * Contacts are not here: a business mobile or email is proved by its holder
 * (D113), so a wrong one is sent back to the partner instead.
 */
class ApplicationEditController extends Controller
{
    public function __construct(
        protected OnboardingApplication $application,
        protected Countries $countries,
        protected InternationalMobile $mobiles,
    ) {}

    public function personal(Request $request, BusinessAccount $account, SavePersonalDetails $save): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:255'],
            'country' => ['required', 'string', 'size:2', Rule::in($this->countries->codes())],
            'nationality' => ['required', 'string', 'size:2', Rule::in(array_keys($this->mobiles->codes()))],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->saved(fn () => $save->handle($account, new PersonalDetails(
            legalName: $validated['legal_name'],
            country: $validated['country'],
            nationality: $validated['nationality'],
        ), $this->staff($request, $validated['reason'])));
    }

    public function business(Request $request, BusinessAccount $account, SaveBusinessSetup $save): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:160'],
            'has_address' => ['required', 'boolean'],
            ...AddressPlaceInput::rules(['exclude_unless:has_address,true']),
            'detailed_address' => ['exclude_unless:has_address,true', 'required', 'string', 'max:500'],
            'postcode' => ['exclude_unless:has_address,true', 'nullable', 'string', 'regex:/^\d{4}$/'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->saved(fn () => $save->handle($account, $this->setup(
            $account,
            name: $validated['name'],
            address: $validated['has_address'] ? [
                ...app(AddressPlaceInput::class)->resolve($validated),
                'detailed_address' => $validated['detailed_address'],
                'postcode' => $validated['postcode'] ?? null,
            ] : null,
        ), $this->staff($request, $validated['reason'])));
    }

    public function domain(Request $request, BusinessAccount $account, SaveBusinessSetup $save): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'domain_name' => ['required', 'string', 'max:63'],
            'domain_extension' => ['required', 'string', 'max:24'],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        return $this->saved(fn () => $save->handle($account, $this->setup(
            $account,
            domainName: $validated['domain_name'],
            domainExtension: $validated['domain_extension'],
        ), $this->staff($request, $validated['reason'])));
    }

    /**
     * The business as it stands, with only what this edit changes: the
     * contacts always as they are, the address only when given.
     *
     * @param  array{division_id: int, district_id: int, upazila_id: int|null, union_id: int|null, area_id?: int|null, detailed_address: string, postcode: string|null}|null  $address
     */
    protected function setup(BusinessAccount $account, ?string $name = null, ?array $address = null, ?string $domainName = null, ?string $domainExtension = null): BusinessSetup
    {
        return new BusinessSetup(
            businessName: $name ?? $account->name,
            domainName: $domainName ?? (string) $account->preferred_domain_name,
            domainExtension: $domainExtension ?? (string) $account->preferred_domain_extension,
            businessMobile: $account->business_mobile,
            businessEmail: $account->business_email,
            address: $address,
        );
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
