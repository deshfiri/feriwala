<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\Models\PendingRegistration;
use App\Domain\Account\Registration\RegistrationEmail;
use App\Support\Localization\Countries;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Arr;

/**
 * Keeps a filled-in registration form and sends its verification email (D152).
 * No account exists until {@see CompleteRegistration}.
 */
class StartRegistration
{
    /** What the account is made from. Nothing else in the form is kept. */
    public const DETAILS = [
        'name', 'email', 'mobile', 'password', 'country', 'date_of_birth', 'gender', 'nationality', 'referral_code', 'invitation',
    ];

    public function __construct(
        protected RegistrationEmail $email,
        protected Countries $countries,
        protected DatabaseManager $database,
    ) {}

    /**
     * @param  array<string, mixed>  $details  already validated
     *
     * @throws ResendTooSoon
     * @throws TooManyCodes when the address has been written to too often; nothing is kept
     */
    public function handle(array $details, string $locale): PendingRegistration
    {
        return $this->database->transaction(function () use ($details, $locale): PendingRegistration {
            $registration = PendingRegistration::query()->create([
                ...Arr::only($details, self::DETAILS),
                'country' => $details['country'] ?? $this->countries->default(),
                'locale' => $locale,
                'expires_at' => now()->addDays(PendingRegistration::DAYS),
            ]);

            $this->email->send($registration);

            return $registration;
        });
    }
}
