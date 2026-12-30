<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\ContactVerification\ContactMethod;
use App\Domain\Account\ContactVerification\ContactVerificationLog;
use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\TextedCode;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Domain\Notification\SmsEventSwitch;
use App\Models\User;
use Illuminate\Database\DatabaseManager;

/**
 * The owner proves a mobile during onboarding (D113): a code goes to the
 * number, and only once it is typed back does the account take it, already
 * proved. Until then the old number stays as it was, so a typo never leaves
 * the owner without a working number. Only a mobile not yet verified can be
 * replaced here; a verified one stays until the account is set up (Project
 * Owner, 2026-12-23).
 */
class ChangeOwnerMobileByCode
{
    public const PURPOSE = 'owner-mobile-change';

    public function __construct(
        protected VerificationCodes $codes,
        protected TextedCode $text,
        protected SmsEventSwitch $smsEvents,
        protected RecordAuditLog $audit,
        protected DatabaseManager $database,
        protected ContactVerificationLog $log,
    ) {}

    /**
     * @param  string  $mobile  E.164
     *
     * @throws OnboardingRefused when the owner's mobile is verified already, or another person signs in with it
     * @throws ResendTooSoon
     * @throws SmsEventSwitchedOff
     * @throws CodeNotSent when the text could not go out
     */
    public function sendCode(User $owner, string $mobile): void
    {
        $this->assertNotVerified($owner);

        if (User::query()->where('mobile', $mobile)->whereKeyNot($owner->id)->exists()) {
            throw OnboardingRefused::because('mobile_taken', 'mobile_number');
        }

        if (! $this->smsEvents->isSwitchedOn(SmsEvent::MobileVerification->value)) {
            throw new SmsEventSwitchedOff(SmsEvent::MobileVerification);
        }

        $identifier = $owner->id.':'.$mobile;

        if (! $this->codes->canIssue(self::PURPOSE, $identifier)) {
            throw ResendTooSoon::wait($this->codes->secondsUntilResend(self::PURPOSE, $identifier));
        }

        $this->text->send(self::PURPOSE, $identifier, $mobile, $owner);
    }

    /**
     * @throws OnboardingRefused when the owner's mobile is verified already, the code is wrong, or the number was taken meanwhile
     */
    public function confirm(BusinessAccount $account, User $owner, string $mobile, string $code): void
    {
        $this->assertNotVerified($owner);

        if (! $this->codes->verify(self::PURPOSE, $owner->id.':'.$mobile, trim($code))) {
            throw OnboardingRefused::because('code_wrong', 'code');
        }

        $this->database->transaction(function () use ($account, $owner, $mobile): void {
            if (User::query()->where('mobile', $mobile)->whereKeyNot($owner->id)->lockForUpdate()->exists()) {
                throw OnboardingRefused::because('mobile_taken', 'mobile_number');
            }

            $owner->forceFill(['mobile' => $mobile, 'mobile_verified_at' => now()])->save();

            $this->audit->handle(new AuditEntry(
                action: 'onboarding.mobile_changed',
                actorId: $owner->id,
                auditableType: User::class,
                auditableId: $owner->id,
                // That it changed and was proved, never the numbers themselves.
                after: ['mobile_verified' => true],
                accountId: $account->id,
                module: 'account',
            ));
        });

        $this->log->verified($owner, 'mobile', ContactMethod::MobileOtp);
    }

    /**
     * A verified mobile stays as it is while the account is set up (Project
     * Owner, 2026-12-23): it is changed in Settings once the account is
     * active, or by support if it is wrong.
     *
     * @throws OnboardingRefused
     */
    protected function assertNotVerified(User $owner): void
    {
        if ($owner->mobile_verified_at !== null) {
            throw OnboardingRefused::because('mobile_locked', 'mobile_number');
        }
    }
}
