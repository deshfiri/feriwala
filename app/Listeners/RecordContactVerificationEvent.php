<?php

namespace App\Listeners;

use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Auth\Events\Verified;

/**
 * Adds "email verified" to the contact verification history, for Banij users
 * and Suppliers, whether by the emailed link or by a code.
 */
class RecordContactVerificationEvent
{
    public function __construct(protected ContactVerificationLog $log) {}

    public function handle(Verified $event): void
    {
        $identity = $event->user;

        if (! $identity instanceof User && ! $identity instanceof Supplier) {
            return;
        }

        $this->log->verified($identity, 'email', $this->log->takeExpectedEmailMethod());
    }
}
