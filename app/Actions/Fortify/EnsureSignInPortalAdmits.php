<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Support\Security\SignInPortal;
use Closure;
use Illuminate\Auth\Events\Failed;
use Illuminate\Http\Request;
use Illuminate\Support\Timebox;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

/**
 * Turns away an account that signs in on another page ({@see SignInPortal}).
 *
 * Before the password is looked at, and with exactly the answer, the throttle
 * and the event an unknown address gets. Saying "use the admin page" would tell
 * whoever is asking that the address belongs to Banij's staff.
 *
 * So would the wait. Only an address the page knows gets as far as the slow
 * password check, so from here on every refusal takes the same time.
 */
class EnsureSignInPortalAdmits
{
    public function __construct(
        protected LoginRateLimiter $limiter,
        protected Timebox $timebox,
    ) {}

    public function handle(Request $request, Closure $next): mixed
    {
        return $this->timebox->call(function (Timebox $timebox) use ($request, $next) {
            $this->refuseOtherPortals($request);

            $response = $next($request);

            // The steps after this one hand a refusal back as a response with
            // the exception on it, so only an answer without one got in.
            if (! isset($response->exception)) {
                // Already here, because a second factor may still be asked for,
                // and somebody who leaves it too long has to find the way back.
                SignInPortal::fromRequest($request)->remember();

                $timebox->returnEarly();
            }

            return $response;
        }, config()->integer('auth.timebox_duration'));
    }

    /**
     * @throws ValidationException
     */
    protected function refuseOtherPortals(Request $request): void
    {
        $email = $request->input(Fortify::username());
        $user = is_string($email) ? User::query()->where('email', $email)->first() : null;

        if ($user === null || SignInPortal::fromRequest($request)->admits($user)) {
            return;
        }

        event(new Failed('web', null, [
            Fortify::username() => $email,
            'password' => $request->input('password'),
        ]));

        $this->limiter->increment($request);

        throw ValidationException::withMessages([Fortify::username() => [trans('auth.failed')]]);
    }
}
