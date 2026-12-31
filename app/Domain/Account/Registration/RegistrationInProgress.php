<?php

namespace App\Domain\Account\Registration;

use App\Domain\Account\Models\PendingRegistration;
use Illuminate\Contracts\Session\Session;

/**
 * The registration this browser is in the middle of, if any (D152).
 *
 * Kept in the session by the browser that filled in the form, or that proved
 * the password of it, so only that browser is taken on without opening the link.
 */
class RegistrationInProgress
{
    private const KEY = 'registration.in_progress';

    /** How long after the account is made this browser is still signed in to it. */
    private const HAND_OVER_MINUTES = 60;

    public function __construct(
        protected Session $session,
    ) {}

    public function remember(PendingRegistration $registration): void
    {
        $this->session->put(self::KEY, $registration->public_id);
    }

    public function forget(): void
    {
        $this->session->forget(self::KEY);
    }

    public function id(): ?string
    {
        $id = $this->session->get(self::KEY);

        return is_string($id) ? $id : null;
    }

    public function is(PendingRegistration $registration): bool
    {
        return $this->id() === $registration->public_id;
    }

    /** Waiting still, or made into an account a moment ago on another device. */
    public function find(): ?PendingRegistration
    {
        $id = $this->id();
        $registration = $id === null ? null : PendingRegistration::query()->where('public_id', $id)->first();

        if ($registration === null) {
            return null;
        }

        return $registration->isWaiting()
            || $registration->completed_at?->isAfter(now()->subMinutes(self::HAND_OVER_MINUTES)) === true
            ? $registration
            : null;
    }
}
