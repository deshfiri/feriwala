<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\Actions\UpdateProfilePhoto;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
            ],
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user('web')->fill($request->validated());

        if ($request->user('web')->isDirty('email')) {
            $request->user('web')->email_verified_at = null;
        }

        $request->user('web')->save();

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
}
