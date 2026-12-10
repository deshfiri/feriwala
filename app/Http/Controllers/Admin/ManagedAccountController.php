<?php

namespace App\Http\Controllers\Admin;

use App\Concerns\PasswordValidationRules;
use App\Domain\Account\Actions\ChangeAccountType;
use App\Domain\Account\Actions\CreateManagedAccount;
use App\Domain\Account\Actions\ManagePasswordSetup;
use App\Domain\Account\Actions\SetPasswordByStaff;
use App\Domain\Account\Actions\UpdatePartnerDetailsByStaff;
use App\Domain\Account\Actions\VerifyContactManually;
use App\Domain\Account\ContactVerification\ManualCheckMethod;
use App\Domain\Account\Enums\AccountType;
use App\Domain\Account\Models\BusinessAccount;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * Staff opening a Client/Partner account on someone's behalf, and managing its
 * password-setup invitation.
 *
 * The owner normally sets their own password through an expiring, single-use
 * link. Where they cannot, staff may set one for them ({@see setPassword()});
 * it is hashed on save and never shown back.
 */
class ManagedAccountController extends Controller
{
    use PasswordValidationRules;

    public function create(Request $request): Response
    {
        Gate::authorize('create', BusinessAccount::class);

        return Inertia::render('admin/accounts/create', [
            'countries' => app(Countries::class)->options(),
            'default_country' => app(Countries::class)->default(),
            'dialling_codes' => app(InternationalMobile::class)->options(),
        ]);
    }

    public function store(Request $request, CreateManagedAccount $create): RedirectResponse
    {
        Gate::authorize('create', BusinessAccount::class);

        $account = $create->handle($this->actor($request), $request->only([
            'name', 'business_name', 'email', 'mobile', 'mobile_country', 'country', 'referral_code', 'reason',
            'password_mode', 'password', 'password_confirmation',
        ]));

        return to_route('admin.accounts.show', $account)
            ->with('success', __($request->input('password_mode') === 'set' ? 'managed_accounts.created_with_password' : 'managed_accounts.created'));
    }

    public function sendSetupLink(Request $request, BusinessAccount $account, ManagePasswordSetup $setup): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $this->guard(fn () => $setup->issue($account->owner()->firstOrFail(), ManagePasswordSetup::USERS, $this->actor($request), $validated['reason']));

        return back()->with('success', __('managed_accounts.link_sent'));
    }

    public function revokeSetupLink(Request $request, BusinessAccount $account, ManagePasswordSetup $setup): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:1000']]);

        $this->guard(fn () => $setup->revoke($account->owner()->firstOrFail(), ManagePasswordSetup::USERS, $this->actor($request), $validated['reason']));

        return back()->with('success', __('managed_accounts.link_revoked'));
    }

    /**
     * Set the owner's password for them, when they could not use the setup
     * link. Staff hand the password over; it is never shown back or stored in
     * the clear.
     */
    public function setPassword(Request $request, BusinessAccount $account, SetPasswordByStaff $setPassword): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'password' => $this->passwordRules(),
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $this->guard(fn () => $setPassword->handle(
            $account->owner()->firstOrFail(),
            $validated['password'],
            $this->actor($request),
            $validated['reason'],
        ));

        return back()->with('success', __('managed_accounts.password_set'));
    }

    /**
     * Correct the business name and the owner's details on their behalf.
     */
    public function updateDetails(Request $request, BusinessAccount $account, UpdatePartnerDetailsByStaff $update): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $this->guard(fn () => $update->handle($this->actor($request), $account, $request->only([
            'business_name', 'name', 'email', 'mobile', 'mobile_country', 'date_of_birth', 'gender', 'country', 'nationality', 'reason',
        ])));

        return back()->with('success', __('managed_accounts.details_updated'));
    }

    public function changeAccountType(Request $request, BusinessAccount $account, ChangeAccountType $change): RedirectResponse
    {
        Gate::authorize('manageIdentity', $account);

        $validated = $request->validate([
            'account_type' => ['required', Rule::enum(AccountType::class)],
            'reason' => ['required', 'string', 'max:1000'],
        ]);

        $this->guard(fn () => $change->handle(
            $this->actor($request),
            $account,
            AccountType::from($validated['account_type']),
            $validated['reason'],
        ));

        return back()->with('success', __('account.account_type.changed'));
    }

    public function verifyContact(Request $request, BusinessAccount $account, VerifyContactManually $verify): RedirectResponse
    {
        Gate::authorize('verifyContactChannel', [$account, (string) $request->input('channel')]);

        $validated = $request->validate([
            'channel' => ['required', Rule::in([VerifyContactManually::EMAIL, VerifyContactManually::MOBILE])],
            'reason' => ['required', 'string', 'max:1000'],
            // How the person was checked instead of a code. Optional for older
            // screens; the new verification dialog always sends it.
            'check_method' => ['nullable', Rule::enum(ManualCheckMethod::class)],
            'remarks' => ['nullable', 'string', 'max:2000'],
            'evidence' => ['nullable', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
            'confirm' => ['sometimes', 'accepted'],
        ]);

        $this->guard(fn () => $verify->handle(
            $this->actor($request),
            $account->owner()->firstOrFail(),
            $validated['channel'],
            $validated['reason'],
            isset($validated['check_method']) ? ManualCheckMethod::from($validated['check_method']) : null,
            $validated['remarks'] ?? null,
            $request->file('evidence'),
        ));

        return back()->with('success', __('managed_accounts.verified'));
    }

    protected function guard(callable $change): void
    {
        try {
            $change();
        } catch (InvalidArgumentException $exception) {
            throw ValidationException::withMessages(['reason' => $exception->getMessage()]);
        }
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();

        abort_if(! $user instanceof User, 403);

        return $user;
    }
}
