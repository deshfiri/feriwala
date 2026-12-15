<?php

namespace App\Http\Responses;

use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Symfony\Component\HttpFoundation\Response;

/**
 * A reset that did not go through, said the same way whatever the reason
 * (§31.3). Fortify's own answer is the broker's, and "we can't find a user with
 * that email address" would tell anybody with a made-up link who has an account.
 */
class FailedPasswordResetResponse implements FailedPasswordResetResponseContract
{
    public function toResponse($request): Response
    {
        $message = trans(Password::INVALID_TOKEN);

        if ($request->wantsJson()) {
            throw ValidationException::withMessages(['email' => [$message]]);
        }

        return back()->withInput($request->only('email'))->withErrors(['email' => $message]);
    }
}
