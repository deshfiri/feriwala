<?php

namespace App\Domain\Account\Registration;

use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\Models\PendingRegistration;
use App\Support\Security\OwnAddress;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;

/**
 * The verification email of a registration that is not an account yet.
 *
 * The code belongs to the registration, not to the address: a second sign-up
 * with the same address has its own, and neither can be finished with the
 * other's.
 */
class RegistrationEmail
{
    public const PURPOSE = 'registration-email';

    public function __construct(
        protected VerificationEmail $email,
    ) {}

    /**
     * @throws ResendTooSoon
     * @throws TooManyCodes
     */
    public function send(PendingRegistration $registration): void
    {
        $this->email->assertMaySend(self::PURPOSE, $registration->public_id, $registration->email);

        $this->email->send(
            self::PURPOSE,
            $registration->public_id,
            Notification::route('mail', $registration->email),
            $this->link($registration),
            $registration->locale,
        );
    }

    /** Signed for the path alone, and always on Banij's own address. */
    public function link(PendingRegistration $registration): string
    {
        return OwnAddress::for(URL::temporarySignedRoute(
            'verification.registration',
            now()->addMinutes(VerificationEmail::MINUTES),
            ['registration' => $registration->public_id],
            absolute: false,
        ));
    }
}
