<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Account\Actions\CompleteRegistration;
use App\Domain\Account\Actions\SendEmailVerification;
use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\ContactVerification\ContactVerifications;
use App\Domain\Account\Exceptions\RegistrationRefused;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Domain\Account\Registration\RegistrationInProgress;
use App\Domain\Account\Registration\VerificationEmail;
use App\Domain\Account\Registration\VerificationSteps;
use App\Domain\Account\VerificationCodes;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Erp\MobileVerificationController;
use App\Http\Responses\VerificationScreen;
use App\Models\User;
use App\Support\Localization\InternationalMobile;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Verifying an email address and then a mobile number, on one screen at one
 * address (D152). The screen always shows the first step not done, so coming
 * back to it is carrying on where one left off.
 *
 * A registration becomes an account here, by the code or by the link. The
 * mobile's own code is sent and checked by {@see MobileVerificationController}.
 */
class VerificationController extends Controller
{
    /** The form's own values, for the registration page to fill itself in with again. */
    public const PREFILL = 'registration.prefill';

    public function __construct(
        protected RegistrationInProgress $inProgress,
        protected VerificationScreen $screen,
        protected VerificationSteps $steps,
        protected VerificationCodes $codes,
    ) {}

    public function show(Request $request, MobileVerificationController $mobile): Response|RedirectResponse
    {
        $user = $request->user('web') ?? $this->finishedElsewhere($request);

        if ($user instanceof User) {
            return match ($this->steps->next($user)) {
                'email' => $this->screen->forEmailOf($user),
                'mobile' => $mobile->screenFor($user),
                default => redirect()->to($this->steps->urlAfter($user)),
            };
        }

        $registration = $this->inProgress->find();

        if ($registration?->isWaiting() === true) {
            return $this->screen->forRegistration($registration);
        }

        $ranOut = $this->inProgress->id() !== null;
        $this->inProgress->forget();

        return $ranOut
            ? to_route('register')->with('info', __('auth.verify.refused.expired'))
            : to_route('login');
    }

    /** Another email, with a new code and a new link. */
    public function sendEmail(Request $request, RegistrationEmail $email, SendEmailVerification $verification, VerificationEmail $limits): RedirectResponse
    {
        $user = $request->user('web');
        $registration = $user === null ? $this->inProgress->find() : null;

        try {
            if ($user instanceof User) {
                if (! $user->hasVerifiedEmail()) {
                    $limits->assertMaySend(SendEmailVerification::PURPOSE, $user->email, $user->email);
                    $verification->handle($user);
                    $this->screen->noteSent(SendEmailVerification::PURPOSE, $user->email);
                }
            } elseif ($registration?->isWaiting() === true) {
                $email->send($registration);
                $this->screen->noteSent(RegistrationEmail::PURPOSE, $registration->public_id);
            }
        } catch (ResendTooSoon) {
            throw ValidationException::withMessages(['resend' => __('common.verify_mobile.wait')]);
        } catch (TooManyCodes $refused) {
            throw ValidationException::withMessages(['resend' => $refused->getMessage()]);
        }

        return to_route('verification.show');
    }

    public function verifyEmail(Request $request, ContactVerifications $contacts, CompleteRegistration $complete): RedirectResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'digits:'.VerificationCodes::LENGTH]])['code'];
        $user = $request->user('web');

        if ($user instanceof User) {
            return $contacts->confirm($user, 'email', $code) ? to_route('verification.show') : throw $this->wrongCode();
        }

        $registration = $this->inProgress->find();

        // Verified on another device meanwhile, or its time ran out: the screen says which.
        if ($registration?->isWaiting() !== true) {
            return to_route('verification.show');
        }

        if (! $this->codes->verify(RegistrationEmail::PURPOSE, $registration->public_id, $code)) {
            throw $this->wrongCode();
        }

        return $this->complete($request, $complete, $registration, ContactMethod::EmailOtp);
    }

    /**
     * The link in the email. In the browser that filled in the form it verifies
     * at once. In any other the page does it, by itself: mail programs open
     * the links in an email to check them, and that alone must verify nobody.
     */
    public function openLink(Request $request, string $registration, CompleteRegistration $complete): Response|RedirectResponse
    {
        $found = $this->fromLink($request, $registration);

        if (! $found instanceof PendingRegistration) {
            return $found;
        }

        return $this->inProgress->is($found)
            ? $this->complete($request, $complete, $found, ContactMethod::EmailLink)
            : $this->screen->forLink($request->getRequestUri());
    }

    public function confirmLink(Request $request, string $registration, CompleteRegistration $complete): RedirectResponse
    {
        $found = $this->fromLink($request, $registration);

        return $found instanceof PendingRegistration
            ? $this->complete($request, $complete, $found, ContactMethod::EmailLink)
            : $found;
    }

    /** Back to the form, filled in as it was but for the password. */
    public function startOver(InternationalMobile $mobiles): RedirectResponse
    {
        $registration = $this->inProgress->find();
        $this->inProgress->forget();

        if ($registration?->isWaiting() !== true) {
            return to_route('register');
        }

        $mobile = $mobiles->split($registration->mobile, $registration->country);
        $registration->delete();

        return to_route('register', array_filter([
            'invitation' => $registration->invitation,
            'ref' => $registration->referral_code,
        ]))->with(self::PREFILL, [
            'name' => $registration->name,
            'email' => $registration->email,
            'country' => $registration->country,
            'mobile' => $mobile['national'] ?? '',
            'mobile_country' => $mobile['country'] ?? $registration->country,
        ]);
    }

    /** The registration a genuine link is for, or where the link leads instead. */
    protected function fromLink(Request $request, string $id): PendingRegistration|RedirectResponse
    {
        $registration = $request->hasValidRelativeSignature()
            ? PendingRegistration::query()->where('public_id', $id)->first()
            : null;

        if ($registration?->isWaiting() === true) {
            return $registration;
        }

        if ($request->user('web') !== null || $this->inProgress->id() !== null) {
            return to_route('verification.show')->with('info', $registration?->completed_at === null ? __('auth.verify.link_expired') : null);
        }

        return to_route('login')->with('info', $registration?->completed_at === null
            ? __('auth.verify.link_expired_sign_in')
            : __('auth.verify.link_used'));
    }

    /**
     * @throws ValidationException
     */
    protected function complete(Request $request, CompleteRegistration $complete, PendingRegistration $registration, ContactMethod $method): RedirectResponse
    {
        try {
            $user = $complete->handle($registration, $method);
        } catch (RegistrationRefused $refused) {
            // The code or link was right, so there is nothing to try again here.
            Inertia::flash('toast', ['type' => 'error', 'message' => $refused->getMessage()]);

            if ($refused->refusal === 'mobile_taken' && $this->inProgress->is($registration)) {
                return $this->startOver(app(InternationalMobile::class));
            }

            $this->inProgress->forget();

            return to_route('login');
        }

        $this->signIn($request, $user);

        return to_route('verification.show');
    }

    /**
     * The account was made from a link opened on another device. This browser
     * filled in the form, password and all, so it goes on as that person: once,
     * and only while the password is still the one that was typed here.
     */
    protected function finishedElsewhere(Request $request): ?User
    {
        $registration = $this->inProgress->find();
        $user = $registration?->user;

        if ($registration === null || $user === null) {
            return null;
        }

        $this->inProgress->forget();

        if (! hash_equals($registration->password, $user->password) || $user->two_factor_confirmed_at !== null || ! $user->hasPlatformAccess()) {
            return null;
        }

        $this->signIn($request, $user);

        return $user;
    }

    protected function signIn(Request $request, User $user): void
    {
        $present = $request->user('web');

        // Nothing of whoever was signed in here before is carried over.
        if ($present !== null && $present->isNot($user)) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
        }

        $this->inProgress->forget();
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
    }

    protected function wrongCode(): ValidationException
    {
        return ValidationException::withMessages(['code' => __('common.verify_mobile.invalid')]);
    }
}
