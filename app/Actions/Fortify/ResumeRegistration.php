<?php

namespace App\Actions\Fortify;

use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationInProgress;
use App\Http\Controllers\Auth\RegistrationController;
use App\Models\User;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Http\Request;
use Laravel\Fortify\Fortify;

/**
 * Signing in with a registration whose address is not verified yet (D152):
 * there is no account to sign in to, so the right password leads back to
 * verifying the address instead of "these credentials do not match".
 *
 * A wrong password goes on to the ordinary sign-in, which refuses it and counts
 * it as it does any other, so nothing here says that a registration is waiting.
 */
class ResumeRegistration
{
    /** Registrations looked at for one address, newest first ({@see RegistrationController}). */
    private const NEWEST = 3;

    public function __construct(
        protected RegistrationInProgress $inProgress,
        protected Hasher $hasher,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        $registration = $this->waiting($request);

        if ($registration === null) {
            return $next($request);
        }

        $request->session()->regenerate();
        $this->inProgress->remember($registration);

        return to_route('verification.show');
    }

    protected function waiting(Request $request): ?PendingRegistration
    {
        $email = $request->input(Fortify::username());
        $password = $request->input('password');

        if (! is_string($email)
            || ! is_string($password)
            || SignInPortal::fromRequest($request) !== SignInPortal::Partner
            || User::query()->where('email', $email)->exists()) {
            return null;
        }

        return PendingRegistration::query()
            ->waiting()
            ->where('email', $email)
            ->latest('id')
            ->limit(self::NEWEST)
            ->get()
            ->first(fn (PendingRegistration $registration) => $this->hasher->check($password, $registration->password));
    }
}
