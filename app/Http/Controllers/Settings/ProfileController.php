<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\SaveBusinessAddress;
use App\Domain\Account\Actions\UpdateBusinessLogo;
use App\Domain\Account\Actions\UpdateProfilePhoto;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\OnboardingApplication;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Location\PlaceBlock;
use App\Domain\Package\Queries\AccountSubscription;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use App\Support\Security\StaffVisit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        /** @var User $user */
        $user = $request->user('web');

        $platformRole = $user->getRoleNames()
            ->map(fn (string $name) => PlatformRole::tryFrom($name))
            ->filter()
            ->first();

        return Inertia::render('settings/profile', [
            // Every login must confirm its email (User implements MustVerifyEmail).
            'mustVerifyEmail' => true,
            'status' => $request->session()->get('status'),
            // Who this is, for the profile header: their platform role (staff),
            // and how long they have been here. The business comes from `account`.
            'identity' => [
                'platform_role' => $platformRole?->label(),
                'member_since' => $user->created_at?->toIso8601String(),
                'email_verified' => $user->email_verified_at !== null,
                'mobile' => $user->mobile,
                'mobile_verified' => $user->mobile_verified_at !== null,
            ],
            // A Partner sees their whole business account here.
            'business' => $this->business($user),
            // What they may change of it themselves, as the forms open it (D165).
            'business_edit' => $this->businessEdit($user),
            'home_address' => $this->homeAddress($user),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request, PlaceBlock $places, SaveBusinessAddress $saveAddress): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user('web');

        // The owner's own home; left empty, it stays as it is (D165).
        $account = $this->homeOwnerAccount($user);
        $home = $account === null ? null : $places->read($request->input('home_place'), 'home');

        $request->user('web')->fill($request->validated());

        if ($request->user('web')->isDirty('email')) {
            // Staff on a visit correct it from the admin panel, with a reason on
            // record. Here it would quietly move the owner's reset links too.
            if ($request->session()->has('impersonation.admin_id')) {
                throw ValidationException::withMessages(['email' => __('common.settings.profile.email_during_visit')]);
            }

            $request->user('web')->email_verified_at = null;
        }

        DB::transaction(function () use ($request, $account, $home, $saveAddress): void {
            $request->user('web')->save();

            if ($account !== null && $home !== null) {
                $saveAddress->handle(StaffVisit::actor($request), $account, $home, null, ClientAddressType::Residential);
            }
        });

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Set the signed-in person's own profile photo. Partners and platform staff
     * alike; nobody sets anyone else's here.
     */
    public function updatePhoto(Request $request, UpdateProfilePhoto $photos): RedirectResponse
    {
        $request->validate([
            'photo' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(UpdateProfilePhoto::MIME_TYPES)), 'max:'.(UpdateProfilePhoto::MAX_BYTES / 1024)],
        ]);

        /** @var User $user */
        $user = $request->user('web');

        try {
            $photos->handle($user, $request->file('photo'));
        } catch (UnacceptableFile) {
            throw ValidationException::withMessages(['photo' => __('common.settings.profile.photo_invalid')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.profile.photo_saved')]);

        return to_route('profile.edit');
    }

    public function destroyPhoto(Request $request, UpdateProfilePhoto $photos): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user('web');

        $photos->remove($user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.profile.photo_removed')]);

        return to_route('profile.edit');
    }

    /**
     * Everything a business account holds about itself, as its people may see
     * it: who it is, where it stands, what it is on, and how to reach it. Null
     * for staff, who have no business account.
     *
     * @return array<string, mixed>|null
     */
    protected function business(User $user): ?array
    {
        $account = $user->businessAccount;

        if (! $account instanceof BusinessAccount) {
            return null;
        }

        $account->loadMissing('owner');
        $owner = $account->owner;
        $package = app(AccountSubscription::class)->current($account);
        $kyc = $account->kycSubmissions()->latest('id')->first(['id', 'status']);

        return [
            'name' => $account->name,
            'partner_number' => $account->partner_number,
            'status' => ['label' => $account->status->label(), 'tone' => $account->status->tone()],
            'account_type' => $account->account_type->label(),
            'owner' => $owner === null ? null : ['name' => $owner->name, 'email' => $owner->email, 'mobile' => $owner->mobile],
            'email' => $account->business_email ?? $owner?->email,
            'mobile' => $account->business_mobile ?? $owner?->mobile,
            'address' => app(OnboardingApplication::class)->businessAddress($account)?->lines() ?? [],
            'package' => $package === null ? null : [
                'name' => $package['package'] ?? null,
                'status' => ['label' => $package['status_label'], 'tone' => $package['status_tone']],
                'expires_at' => $package['expires_at'] ?? null,
            ],
            'verification' => $kyc === null ? null : ['label' => $kyc->status->label(), 'tone' => $kyc->status->tone()],
            'registered_at' => $account->created_at?->toIso8601String(),
            'activated_at' => $account->activated_at?->toIso8601String(),
        ];
    }

    /**
     * What the business's Edit opens with, for whoever may change the business;
     * null for everyone else. While the account is being set up, its
     * application is where these are changed.
     *
     * @return array<string, mixed>|null
     */
    protected function businessEdit(User $user): ?array
    {
        $account = $user->businessAccount;

        if ($account === null || ! app(UpdateBusinessLogo::class)->mayChange($user) || $account->status->isOnboarding()) {
            return null;
        }

        $application = app(OnboardingApplication::class);
        $address = $application->businessAddress($account);

        return [
            'address' => $address === null ? null : $application->addressForm($address),
            'dialling_codes' => app(InternationalMobile::class)->options(),
        ];
    }

    /**
     * The owner's home as it is written and as the form opens it; null for
     * anyone who has none to change here.
     *
     * @return array{lines: list<string>, form: array<string, mixed>|null}|null
     */
    protected function homeAddress(User $user): ?array
    {
        $account = $this->homeOwnerAccount($user);

        if ($account === null) {
            return null;
        }

        $application = app(OnboardingApplication::class);
        $address = $application->residentialAddress($account);

        return [
            'lines' => $address?->lines() ?? [],
            'form' => $address === null ? null : $application->addressForm($address),
        ];
    }

    /** The account whose owner this is, once it is set up. */
    protected function homeOwnerAccount(User $user): ?BusinessAccount
    {
        $account = $user->businessAccount;

        return $account !== null && $account->owner_id === $user->id && ! $account->status->isOnboarding() ? $account : null;
    }
}
