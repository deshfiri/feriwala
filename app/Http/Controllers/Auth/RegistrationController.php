<?php

namespace App\Http\Controllers\Auth;

use App\Actions\Fortify\CreateNewUser;
use App\Domain\Account\Actions\StartRegistration;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\Registration\RegistrationInProgress;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use Laravel\Fortify\Contracts\RegisterResponse;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

/**
 * Fortify's registration, without the account (D152): the form is checked and
 * kept, and its verification email goes out. The account is made, and the
 * person signed in, by {@see VerificationController} once the address is
 * verified.
 */
class RegistrationController extends RegisteredUserController
{
    public function __construct(
        StatefulGuard $guard,
        protected CreateNewUser $form,
        protected StartRegistration $start,
        protected RegistrationInProgress $inProgress,
    ) {
        parent::__construct($guard);
    }

    public function store(Request $request, CreatesNewUsers $creator): RegisterResponse
    {
        $email = $request->input('email');

        if (is_string($email)) {
            $request->merge(['email' => Str::lower(trim($email))]);
        }

        $details = $this->form->validate($request->all());
        $before = $this->inProgress->find();

        try {
            $registration = $this->start->handle($details, App::getLocale());
        } catch (TooManyCodes|ResendTooSoon $refused) {
            throw ValidationException::withMessages(['email' => $refused->getMessage()]);
        }

        // The form sent again from this browser takes the place of the last one.
        if ($before?->isWaiting() === true) {
            $before->delete();
        }

        $this->inProgress->remember($registration);

        return app(RegisterResponse::class);
    }
}
