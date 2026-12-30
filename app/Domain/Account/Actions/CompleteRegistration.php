<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\Exceptions\RegistrationRefused;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Domain\Account\VerificationCodes;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Makes the account of a registration whose email address has just been
 * verified, by the link or by the code (D152).
 *
 * Once, however often it is asked: the link and the code used at the same
 * moment wait for each other, and the second finds the account already made.
 * Both stop working here, and so does every other registration still waiting on
 * the same address.
 */
class CompleteRegistration
{
    public function __construct(
        protected OpenPartnerAccount $open,
        protected AdvanceAccountPastVerification $advance,
        protected VerificationCodes $codes,
        protected ContactVerificationLog $log,
        protected DatabaseManager $database,
    ) {}

    /**
     * @throws RegistrationRefused
     */
    public function handle(PendingRegistration $registration, ContactMethod $method): User
    {
        $made = false;

        try {
            $user = $this->database->transaction(function () use ($registration, &$made): User {
                /** @var PendingRegistration|null $locked */
                $locked = PendingRegistration::query()->whereKey($registration->getKey())->lockForUpdate()->first();

                if ($locked?->user !== null) {
                    return $locked->user;
                }

                if ($locked === null || ! $locked->isWaiting()) {
                    throw RegistrationRefused::because('expired');
                }

                $this->assertStillFree($locked);

                $user = $this->open->handle([
                    ...$locked->only(StartRegistration::DETAILS),
                    'accepted_at' => $locked->created_at,
                ], $locked->locale);
                $user->markEmailAsVerified();

                $locked->forceFill(['completed_at' => now(), 'user_id' => $user->id])->save();

                PendingRegistration::query()->where('email', $locked->email)->whereNull('completed_at')->delete();

                $made = true;

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            // Two registrations with one address or number, verified together.
            $this->assertStillFree($registration);

            throw RegistrationRefused::because('expired');
        }

        $this->codes->forget(RegistrationEmail::PURPOSE, $registration->public_id);

        if ($made) {
            event(new Registered($user));

            $this->log->expectEmailMethod($method);
            event(new Verified($user));
            $this->log->expectEmailMethod(null);

            if ($user->businessAccount !== null) {
                $this->advance->handle($user->businessAccount, 'Email verified.');
            }
        }

        return $user;
    }

    /**
     * @throws RegistrationRefused
     */
    protected function assertStillFree(PendingRegistration $registration): void
    {
        foreach (['email', 'mobile'] as $contact) {
            if (User::query()->where($contact, $registration->{$contact})->exists()) {
                throw RegistrationRefused::because($contact.'_taken');
            }
        }
    }
}
