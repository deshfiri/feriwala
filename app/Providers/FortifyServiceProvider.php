<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\EnsureSignInPortalAdmits;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\ResumeRegistration;
use App\Domain\Account\Actions\AcceptStaffInvitation;
use App\Domain\Account\Enums\Gender;
use App\Domain\Account\Models\AccountInvitation;
use App\Domain\Account\Registration\RegistrationInProgress;
use App\Http\Controllers\Auth\RegistrationController;
use App\Http\Controllers\Auth\TwoFactorChallengeController;
use App\Http\Controllers\Auth\VerificationController;
use App\Http\Middleware\LimitSignUps;
use App\Http\Responses\FailedPasswordResetLinkResponse;
use App\Http\Responses\FailedPasswordResetResponse;
use App\Http\Responses\LockoutResponse;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\PasskeyLoginResponse;
use App\Http\Responses\PasswordResetResponse;
use App\Http\Responses\RegisterResponse;
use App\Http\Responses\TwoFactorLoginResponse;
use App\Http\Responses\VerifyEmailResponse;
use App\Models\User;
use App\Support\Localization\Countries;
use App\Support\Localization\InternationalMobile;
use App\Support\Security\LoginThrottle;
use App\Support\Security\OwnAddress;
use App\Support\Security\PasswordPolicy;
use App\Support\Security\SignInPortal;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Inertia\Inertia;
use Laravel\Fortify\Actions\AttemptToAuthenticate;
use Laravel\Fortify\Actions\CanonicalizeUsername;
use Laravel\Fortify\Actions\EnsureLoginIsNotThrottled;
use Laravel\Fortify\Actions\PrepareAuthenticatedSession;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\FailedPasswordResetResponse as FailedPasswordResetResponseContract;
use Laravel\Fortify\Contracts\LockoutResponse as LockoutResponseContract;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\PasswordResetResponse as PasswordResetResponseContract;
use Laravel\Fortify\Contracts\RedirectsIfTwoFactorAuthenticatable;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\VerifyEmailResponse as VerifyEmailResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;
use Laravel\Fortify\LoginRateLimiter;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;
use Laravel\Passkeys\Contracts\PasskeyUser;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkeys;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, TwoFactorLoginResponse::class);
        $this->app->singleton(LockoutResponseContract::class, LockoutResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->bind(PasswordResetResponseContract::class, PasswordResetResponse::class);
        $this->app->bind(FailedPasswordResetResponseContract::class, FailedPasswordResetResponse::class);
        $this->app->bind(TwoFactorAuthenticatedSessionController::class, TwoFactorChallengeController::class);
        $this->app->bind(RegisteredUserController::class, RegistrationController::class);

        /*
         * The reset form answers the same way whether or not the address has an
         * account (§31.3). Fortify's own response reports the broker's status,
         * which makes the form an enumeration oracle that needs no credentials.
         */
        $this->app->singleton(
            FailedPasswordResetLinkRequestResponseContract::class,
            FailedPasswordResetLinkResponse::class,
        );

        /*
         * Every Fortify action that touches the limiter — the throttle check,
         * both failure paths and the success path — asks the container for the
         * concrete class, so replacing it here replaces it for all of them
         * (§6). {@see LoginThrottle} adds the per-address limit Fortify's own
         * has no notion of.
         */
        $this->app->singleton(LoginRateLimiter::class, LoginThrottle::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureViews();
        $this->configureRateLimiting();

        // The reset link is on Banij's own address, never the request's host.
        ResetPassword::createUrlUsing(fn (object $notifiable, string $token): string => OwnAddress::for(route('password.reset', [
            'token' => $token,
            'email' => $notifiable instanceof CanResetPassword ? $notifiable->getEmailForPasswordReset() : '',
        ], false)));
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        // Verification lands through the same resolver as login (D23): a fixed
        // `/dashboard` is what locked platform staff out at the front door.
        $this->app->singleton(
            VerifyEmailResponseContract::class,
            VerifyEmailResponse::class,
        );

        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        $this->configureSignInPortals();
    }

    /**
     * Partners and Banij's staff each sign in on their own page
     * ({@see SignInPortal}), by password and by passkey alike.
     */
    private function configureSignInPortals(): void
    {
        // Fortify's own steps, in its own order, with the page checked before
        // the password is, and somebody still verifying led back to it (D152).
        Fortify::authenticateThrough(fn () => [
            EnsureLoginIsNotThrottled::class,
            CanonicalizeUsername::class,
            EnsureSignInPortalAdmits::class,
            ResumeRegistration::class,
            RedirectsIfTwoFactorAuthenticatable::class,
            AttemptToAuthenticate::class,
            PrepareAuthenticatedSession::class,
        ]);

        // In the words an unknown passkey gets, like a password on the wrong page.
        Passkeys::authorizeLoginUsing(function (Request $request, PasskeyUser $user): bool {
            if ($user instanceof User && SignInPortal::fromRequest($request)->admits($user)) {
                return true;
            }

            throw InvalidPasskeyException::make(__('Passkey not recognized. It may have been removed from your account.'));
        });

        Event::listen([Login::class, Logout::class], function (Login|Logout $event) {
            if ($event->guard === 'web' && $event->user instanceof User) {
                SignInPortal::behind($event->user)->remember();
            }
        });
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'portal' => SignInPortal::fromRequest($request)->value,
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            'staffInvitation' => $this->staffInvitation($request),
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => PasswordPolicy::hint(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'portal' => SignInPortal::fromRequest($request)->value,
            'status' => $request->session()->get('status'),
        ]));

        Fortify::registerView(fn (Request $request) => $this->verifyingAlready($request) ?? Inertia::render('auth/register', [
            'staffInvitation' => $this->staffInvitation($request),

            /*
             * The same policy the validator applies, in the form a password
             * manager reads. Both of these screens declared the prop and neither
             * was given it, so the two flows where a password is *first* chosen
             * were the two with no guidance at all.
             */
            'passwordRules' => PasswordPolicy::hint(),

            /*
             * The pickers come from the same lists the validator checks against
             * (§5.2). A form offering options the rules refuse — or refusing
             * ones it offers — is the failure mode this avoids.
             */
            'countries' => app(Countries::class)->options(),
            'defaultCountry' => app(Countries::class)->default(),
            'genders' => Gender::options(),
            // A mobile from any country (D39), as a calling code plus the number.
            'diallingCodes' => app(InternationalMobile::class)->options(),

            // Prefilled from a referral link so the code is not retyped, and so
            // a referrer who shared a link is actually credited (§25.1).
            'referralCode' => $request->string('ref')->toString() ?: null,

            // As it was typed, for somebody who came back to correct it (D152).
            'prefill' => $request->session()->get(VerificationController::PREFILL),
        ]));

        // Everybody verifies on one screen (D152); this is where `verified` sends them.
        Fortify::verifyEmailView(fn () => to_route('verification.show'));

        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));

        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        // Sign-up and reset links ({@see LimitSignUps}): per address, per form.
        RateLimiter::for('sign-up', function (Request $request) {
            return Limit::perMinute(10)->by('sign-up|'.$request->route()?->getName().'|'.$request->ip());
        });

        // Verifying (D152). By person first, so that people sharing one address,
        // as a phone network's do, do not use up each other's tries.
        RateLimiter::for('verification-send', fn (Request $request) => [
            Limit::perMinute(4)->by('verification-send|'.$this->whoVerifies($request)),
            Limit::perMinute(30)->by('verification-send|'.$request->ip()),
        ]);
        RateLimiter::for('verification-check', fn (Request $request) => [
            Limit::perMinute(10)->by('verification-check|'.$this->whoVerifies($request)),
            Limit::perMinute(60)->by('verification-check|'.$request->ip()),
        ]);

        /*
         * There is deliberately no `login` limiter here, and `fortify.limiters.login`
         * is null so Fortify uses its own pipeline instead (§6).
         *
         * The `throttle` middleware counts **requests**, and login is one of the
         * few endpoints where that is the wrong unit: a successful sign-in would
         * spend from the same budget as a guess, so somebody who signs in, signs
         * out and signs in again is treated as an attacker. {@see LoginThrottle}
         * counts failures only, which is what a limit on guessing means.
         */
        RateLimiter::for('passkeys', function (Request $request) {
            // Whatever was sent: validation has not seen it yet.
            $credentialId = $request->input('credential.id');

            return Limit::perMinute(10)->by(
                (is_string($credentialId) && $credentialId !== '' ? $credentialId : $request->session()->getId()).'|'.$request->ip(),
            );
        });
    }

    private function whoVerifies(Request $request): string
    {
        return (string) ($request->user('web')?->getAuthIdentifier() ?? app(RegistrationInProgress::class)->id() ?? $request->ip());
    }

    /**
     * Where somebody still verifying is taken instead of an empty form (D152).
     * An invitation link is a registration of its own.
     */
    private function verifyingAlready(Request $request): ?RedirectResponse
    {
        return ! $request->has('invitation') && app(RegistrationInProgress::class)->find()?->isWaiting() === true
            ? to_route('verification.show')
            : null;
    }

    /**
     * The invitation a visitor arrived with, for the sign-in and register pages.
     *
     * Someone invited to work in an account usually has no login yet, so the
     * link lands them on register or sign-in first. Naming the business there
     * is what makes the detour make sense rather than look like a dead end.
     *
     * The token identifies the invitation; it authorises nothing. Acceptance
     * checks who is signed in ({@see AcceptStaffInvitation}).
     *
     * @return array{token: string, account: string, role: string}|null
     */
    private function staffInvitation(Request $request): ?array
    {
        $token = $request->query('invitation');

        if (! is_string($token)) {
            return null;
        }

        $invitation = AccountInvitation::query()
            ->with('businessAccount')
            ->where('token', $token)
            ->live()
            ->first();

        if ($invitation === null) {
            return null;
        }

        return [
            'token' => $invitation->token,
            'account' => $invitation->businessAccount->name,
            'role' => $invitation->role->label(),
        ];
    }
}
