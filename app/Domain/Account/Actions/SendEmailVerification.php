<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\Registration\VerificationEmail;
use App\Models\User;
use App\Support\Localization\Locale;
use Illuminate\Support\Facades\URL;

/**
 * The verification email of somebody who already has a login (D152): an account
 * opened in the mobile app, or one whose address was changed. The same message a
 * registration gets, with a code that is checked by {@see ContactVerifications}.
 */
class SendEmailVerification
{
    public const PURPOSE = ContactVerifications::EMAIL_PURPOSE;

    public function __construct(
        protected VerificationEmail $email,
    ) {}

    public function handle(User $user): void
    {
        $this->email->send(
            self::PURPOSE,
            $user->email,
            $user,
            URL::temporarySignedRoute('verification.verify', now()->addMinutes(VerificationEmail::MINUTES), [
                'id' => $user->getKey(),
                'hash' => sha1($user->getEmailForVerification()),
            ]),
            Locale::parse($user->locale)->value,
        );
    }
}
