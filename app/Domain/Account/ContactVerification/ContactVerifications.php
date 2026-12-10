<?php

namespace App\Domain\Account\ContactVerification;

use App\Domain\Account\Actions\AdvanceAccountPastVerification;
use App\Domain\Account\Actions\SendMobileVerificationCode;
use App\Domain\Account\Actions\VerifyMobile;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Models\ContactVerificationEvent;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Supplier\Actions\AdvanceSupplierPastVerification;
use App\Domain\Supplier\Actions\SendSupplierMobileVerificationCode;
use App\Domain\Supplier\Actions\VerifySupplierMobile;
use App\Domain\Supplier\Models\Supplier;
use App\Models\User;
use App\Notifications\Account\ContactVerificationCode;
use App\Notifications\Account\ContactVerificationLink;
use Illuminate\Auth\Events\Verified;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/**
 * The one way an email address or mobile number is verified by code, for
 * Banij users (partners) and Suppliers: the person asking for a code
 * themselves, or staff sending one from the account page.
 *
 * - A mobile code goes through the existing senders, so the SMS switch, the
 *   SMS billing rules, the cooldown and the attempt budget all apply as they
 *   always have; the person can type it in their own panel or on the
 *   verification page.
 * - An email code arrives with a time-limited, signed link to the
 *   verification page, which works without signing in.
 * - Codes are single-use, hashed, short-lived and limited in attempts
 *   ({@see VerificationCodes}). Staff never see a code and never need one.
 * - Every send, success, failure and reset is written to the history.
 */
class ContactVerifications
{
    public const EMAIL_PURPOSE = 'contact-email';

    /** How long the verification page link works. Codes themselves expire much sooner. */
    public const LINK_MINUTES = 60;

    public function __construct(
        protected VerificationCodes $codes,
        protected SendMobileVerificationCode $userMobile,
        protected SendSupplierMobileVerificationCode $supplierMobile,
        protected VerifyMobile $verifyUserMobile,
        protected VerifySupplierMobile $verifySupplierMobile,
        protected AdvanceAccountPastVerification $advanceAccount,
        protected AdvanceSupplierPastVerification $advanceSupplier,
        protected ContactVerificationLog $log,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
    ) {}

    /**
     * Send a code for one channel. `$actor` is the member of staff who asked,
     * or null when the person asked themselves.
     *
     * @param  User|Supplier  $identity
     *
     * @throws ResendTooSoon
     * @throws InvalidArgumentException when the channel is already verified or there is nothing to send to
     */
    public function send(Model $identity, string $channel, ?User $actor = null): void
    {
        $this->assertChannel($channel);

        $contact = $this->contact($identity, $channel);

        if ($contact === null || $contact === '') {
            throw new InvalidArgumentException(__('contact_verification.errors.no_contact'));
        }

        if ($this->isVerified($identity, $channel)) {
            throw new InvalidArgumentException(__('contact_verification.errors.already_verified'));
        }

        if ($channel === 'mobile') {
            $identity instanceof Supplier
                ? $this->supplierMobile->handle($identity)
                : $this->userMobile->handle($identity);

            // Staff sent it, so the person may not be signed in: tell them by
            // email where to type it.
            if ($actor !== null && filled($identity->email)) {
                Notification::send($identity, (new ContactVerificationLink($this->link($identity, 'mobile')))->locale($identity->locale ?? 'en'));
            }
        } else {
            if (! $this->codes->canIssue(self::EMAIL_PURPOSE, $contact)) {
                throw ResendTooSoon::wait($this->codes->secondsUntilResend(self::EMAIL_PURPOSE, $contact));
            }

            $code = $this->codes->issue(self::EMAIL_PURPOSE, $contact);

            Notification::send($identity, (new ContactVerificationCode($code, $this->link($identity, 'email')))->locale($identity->locale ?? 'en'));
        }

        $method = $channel === 'mobile' ? ContactMethod::MobileOtp : ContactMethod::EmailOtp;

        $this->log->record($identity, $channel, ContactVerificationEvent::CODE_SENT, [
            'method' => $method,
            'actor_id' => $actor?->id,
        ]);

        if ($actor !== null) {
            $this->audit->handle(new AuditEntry(
                action: 'identity.'.$channel.'_code_sent_by_staff',
                actorId: $actor->id,
                auditableType: $identity::class,
                auditableId: $identity->getKey(),
                after: ['contact' => ContactVerificationLog::hint($channel, $contact)],
                module: $identity instanceof Supplier ? 'supplier' : 'account',
            ));
        }
    }

    /**
     * Check a code the person typed. True when it was right and the channel is
     * now verified.
     *
     * @param  User|Supplier  $identity
     */
    public function confirm(Model $identity, string $channel, string $code): bool
    {
        $this->assertChannel($channel);

        if ($this->isVerified($identity, $channel)) {
            return true;
        }

        if ($channel === 'mobile') {
            $ok = $identity instanceof Supplier
                ? $this->verifySupplierMobile->handle($identity, $code)
                : $this->verifyUserMobile->handle($identity, $code);

            if (! $ok) {
                $this->log->record($identity, 'mobile', ContactVerificationEvent::FAILED, ['method' => ContactMethod::MobileOtp]);
            }

            return $ok;
        }

        $email = (string) $identity->email;

        if (! $this->codes->verify(self::EMAIL_PURPOSE, $email, $code)) {
            $this->log->record($identity, 'email', ContactVerificationEvent::FAILED, ['method' => ContactMethod::EmailOtp]);

            return false;
        }

        $this->log->expectEmailMethod(ContactMethod::EmailOtp);

        if ($identity->markEmailAsVerified()) {
            event(new Verified($identity));
        }

        $this->log->expectEmailMethod(null);

        $identity instanceof Supplier
            ? $this->advanceSupplier->handle($identity)
            : ($identity->businessAccount === null ? null : $this->advanceAccount->handle($identity->businessAccount, 'Email verified by code.'));

        return true;
    }

    /**
     * Staff mark a channel unverified again, for example after doubt about who
     * holds it. The account's status is not touched; the person verifies the
     * channel again.
     *
     * @param  User|Supplier  $identity
     */
    public function reset(Model $identity, string $channel, User $actor, string $reason): void
    {
        $this->assertChannel($channel);

        if (trim($reason) === '') {
            throw new InvalidArgumentException(__('contact_verification.errors.reason_required'));
        }

        $column = $channel === 'email' ? 'email_verified_at' : 'mobile_verified_at';

        $this->database->transaction(function () use ($identity, $channel, $actor, $reason, $column) {
            /** @var User|Supplier $locked */
            $locked = $identity::query()->lockForUpdate()->findOrFail($identity->getKey());

            if ($locked->{$column} === null) {
                throw new InvalidArgumentException(__('contact_verification.errors.not_verified'));
            }

            $before = $locked->{$column}->toIso8601String();
            $locked->forceFill([$column => null])->save();

            $this->log->record($locked, $channel, ContactVerificationEvent::RESET, ['actor_id' => $actor->id, 'reason' => $reason]);

            $this->audit->handle(new AuditEntry(
                action: 'identity.'.$channel.'_verification_reset',
                actorId: $actor->id,
                auditableType: $locked::class,
                auditableId: $locked->getKey(),
                before: [$column => $before],
                after: [$column => null],
                reason: $reason,
                module: $locked instanceof Supplier ? 'supplier' : 'account',
                isSensitive: true,
            ));
        });

        $identity->refresh();
    }

    /**
     * The verification page for one channel: works without signing in, for
     * {@see LINK_MINUTES}, and only for this identity and channel.
     *
     * @param  User|Supplier  $identity
     */
    public function link(Model $identity, string $channel): string
    {
        return URL::temporarySignedRoute('contact-verification.show', now()->addMinutes(self::LINK_MINUTES), [
            'type' => ContactVerificationLog::typeOf($identity),
            'identity' => $identity->public_id,
            'channel' => $channel,
        ]);
    }

    /**
     * @param  User|Supplier  $identity
     */
    public function isVerified(Model $identity, string $channel): bool
    {
        return ($channel === 'email' ? $identity->email_verified_at : $identity->mobile_verified_at) !== null;
    }

    /**
     * @param  User|Supplier  $identity
     */
    public function secondsUntilResend(Model $identity, string $channel): int
    {
        $contact = (string) $this->contact($identity, $channel);
        $purpose = match (true) {
            $channel === 'email' => self::EMAIL_PURPOSE,
            $identity instanceof Supplier => SendSupplierMobileVerificationCode::PURPOSE,
            default => SendMobileVerificationCode::PURPOSE,
        };

        return $this->codes->secondsUntilResend($purpose, $contact);
    }

    /**
     * @param  User|Supplier  $identity
     */
    protected function contact(Model $identity, string $channel): ?string
    {
        $value = $channel === 'email' ? $identity->email : $identity->mobile;

        return $value === null ? null : (string) $value;
    }

    protected function assertChannel(string $channel): void
    {
        if (! in_array($channel, ['email', 'mobile'], true)) {
            throw new InvalidArgumentException('Unknown contact channel.');
        }
    }
}
