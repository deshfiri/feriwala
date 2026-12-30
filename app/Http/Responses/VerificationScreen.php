<?php

namespace App\Http\Responses;

use App\Domain\Account\Actions\SendEmailVerification;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\MobileVerificationRequirement;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Domain\Account\Registration\VerificationEmail;
use App\Domain\Account\VerificationCodes;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use Illuminate\Contracts\Session\Session;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The one screen an email address and then a mobile number are verified on
 * (D152), for a registration that is not an account yet and for somebody who
 * already has a login.
 *
 * Opening it sends nothing: `send_now` tells the page to ask for the first code
 * itself, once, so that a reload or a prefetch never texts anybody.
 */
class VerificationScreen
{
    private const SENT = 'verification.sent';

    public function __construct(
        protected VerificationCodes $codes,
        protected VerificationEmail $email,
        protected MobileVerificationRequirement $mobile,
        protected InternationalMobile $mobiles,
        protected Session $session,
    ) {}

    public function forRegistration(PendingRegistration $registration): Response
    {
        return $this->render('email', $registration->email, RegistrationEmail::PURPOSE, $registration->public_id, [
            // Somebody joining a business that is set up already has no mobile step.
            'steps' => $this->steps($registration->invitation === null),
            'way_out' => 'start_over',
        ]);
    }

    public function forEmailOf(User $user): Response
    {
        return $this->render('email', $user->email, SendEmailVerification::PURPOSE, $user->email, [
            'steps' => $this->steps($user->ownsBusinessAccount() && $this->mobile->isOpenFor($user)),
            'way_out' => 'sign_out',
        ]);
    }

    /**
     * @param  string  $mobile  the number the code goes to, which may be one they are changing to
     */
    public function forMobileOf(User $user, string $mobile, string $purpose, string $identifier): Response
    {
        $canChange = $user->ownsBusinessAccount();

        return $this->render('mobile', $mobile, $purpose, $identifier, [
            'steps' => $this->steps(true),
            'way_out' => $canChange ? 'change_number' : null,
            'mobile_country' => $this->mobiles->split($mobile, (string) $user->country)['country'] ?? 'BD',
            'dialling_codes' => $canChange ? $this->mobiles->options() : [],
        ]);
    }

    /** A link opened in a browser that did not fill in the form: the page verifies it by itself. */
    public function forLink(string $url): Response
    {
        return Inertia::render('auth/verify', [
            'step' => 'confirm',
            'confirm_url' => $url,
        ]);
    }

    /** Noted by whatever sends a code, so the page does not ask for one again. */
    public function noteSent(string $purpose, string $identifier): void
    {
        $this->session->put(self::SENT, $this->sentKey($purpose, $identifier));
    }

    /**
     * @param  'email'|'mobile'  $step
     * @param  array<string, mixed>  $more
     */
    protected function render(string $step, string $contact, string $purpose, string $identifier, array $more): Response
    {
        $pending = $this->codes->isPending($purpose, $identifier);
        $undelivered = $step === 'email' && $this->email->wasNotDelivered($purpose, $identifier);

        return Inertia::render('auth/verify', [
            'step' => $step,
            'contact' => ContactVerificationLog::hint($step, $contact),
            'code_length' => VerificationCodes::LENGTH,
            'code_pending' => $pending,
            'resend_in' => $this->codes->secondsUntilResend($purpose, $identifier),
            'undelivered' => $undelivered,
            'send_now' => ! $pending
                && ! $undelivered
                && $this->session->get(self::SENT) !== $this->sentKey($purpose, $identifier)
                // Staff looking at a partner's panel never text the partner.
                && ! $this->session->has('impersonation.admin_id'),
            ...$more,
        ]);
    }

    /**
     * @return list<string>
     */
    protected function steps(bool $withMobile): array
    {
        return $withMobile && $this->mobile->isRequired() ? ['email', 'mobile'] : ['email'];
    }

    protected function sentKey(string $purpose, string $identifier): string
    {
        return hash('sha256', $purpose.'|'.$identifier);
    }
}
