<?php

namespace App\Domain\Account\ContactVerification;

use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;

/**
 * A sign-in email or mobile staff changed for a partner or a Vendor (D163).
 *
 * A new one is proved like any other: the address by the link sent to it, the
 * number by a code, or by staff who checked it another way. Until then its
 * holder is led to the verification screen, active account or not.
 */
class ChangedContact
{
    public function __construct(
        protected ContactVerificationLog $log,
        protected DatabaseManager $database,
    ) {}

    /** Whether it is another address or number, not the same one written differently. */
    public static function differs(?string $before, ?string $after): bool
    {
        return mb_strtolower(trim((string) $before)) !== mb_strtolower(trim((string) $after));
    }

    /**
     * Writes the change down, inside the transaction that made it. The link
     * goes out once everything is saved, and only if staff did not verify the
     * address in the same save.
     *
     * @param  User|Supplier  $identity  already holding the new contact, unverified
     */
    public function record(Model $identity, string $channel, User $actor, string $reason): void
    {
        $this->log->record($identity, $channel, ContactVerificationEvent::CONTACT_CHANGED, [
            'actor_id' => $actor->id,
            'reason' => $reason,
        ]);

        if ($channel !== 'email') {
            return;
        }

        $this->database->afterCommit(function () use ($identity): void {
            /** @var User|Supplier|null $saved */
            $saved = $identity::query()->find($identity->getKey());

            if ($saved !== null && ! $saved->hasVerifiedEmail()) {
                // A mail server having a bad moment must not undo the change:
                // the verification screen and the account page both send another.
                rescue(fn () => $saved->sendEmailVerificationNotification());
            }
        });
    }

    /**
     * Whether staff changed this channel and nobody has proved it since.
     *
     * @param  User|Supplier  $identity
     */
    public function awaitsProof(Model $identity, string $channel): bool
    {
        if (($channel === 'email' ? $identity->email_verified_at : $identity->mobile_verified_at) !== null) {
            return false;
        }

        return $this->log->latestVerification($identity, $channel)?->event === ContactVerificationEvent::CONTACT_CHANGED;
    }
}
