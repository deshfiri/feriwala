<?php

namespace App\Support\Security;

use App\Models\User;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * "Remember me" on every other device ends (§6).
 *
 * Ending a session does nothing to a device that ticked "Remember me": its
 * cookie signs it straight back in on its next request. One token stands for
 * every remembered device, so a new one is issued. This device keeps a cookie
 * with the new token if it had one, and stays remembered.
 */
class RememberedDevices
{
    /** Laravel's own life for the cookie, which config/auth.php does not change. */
    public const MINUTES = 576000;

    public static function forgetAllBut(Request $request, User $user): void
    {
        $guard = Auth::guard('web');

        if (! $guard instanceof SessionGuard) {
            return;
        }

        $remembered = $request->cookies->has($guard->getRecallerName());
        $token = Str::random(60);

        $guard->getProvider()->updateRememberToken($user, $token);

        if ($remembered) {
            $jar = $guard->getCookieJar();

            $jar->queue($jar->make(
                $guard->getRecallerName(),
                $user->getAuthIdentifier().'|'.$token.'|'.$guard->hashPasswordForCookie($user->getAuthPassword()),
                self::MINUTES,
            ));
        }
    }
}
