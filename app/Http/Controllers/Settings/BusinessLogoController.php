<?php

namespace App\Http\Controllers\Settings;

use App\Domain\Account\Actions\UpdateBusinessLogo;
use App\Domain\Account\Actions\UpdateProfilePhoto;
use App\Domain\Storage\Exceptions\UnacceptableFile;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

/**
 * The business's own logo, set from the profile page by whoever may change the
 * business (the owner by default). Always the signed-in person's own business.
 */
class BusinessLogoController extends Controller
{
    public function update(Request $request, UpdateBusinessLogo $logos): RedirectResponse
    {
        $user = $this->user($request, $logos);

        $request->validate([
            'logo' => ['required', 'file', 'mimetypes:'.implode(',', array_keys(UpdateProfilePhoto::MIME_TYPES)), 'max:'.(UpdateProfilePhoto::MAX_BYTES / 1024)],
        ]);

        try {
            $logos->handle($user, $request->file('logo'));
        } catch (UnacceptableFile) {
            throw ValidationException::withMessages(['logo' => __('common.settings.profile.photo_invalid')]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.profile.logo_saved')]);

        return to_route('profile.edit');
    }

    public function destroy(Request $request, UpdateBusinessLogo $logos): RedirectResponse
    {
        $logos->remove($this->user($request, $logos));

        Inertia::flash('toast', ['type' => 'success', 'message' => __('common.settings.profile.logo_removed')]);

        return to_route('profile.edit');
    }

    protected function user(Request $request, UpdateBusinessLogo $logos): User
    {
        $user = $request->user('web');

        abort_unless($user instanceof User && $logos->mayChange($user), 403);

        return $user;
    }
}
