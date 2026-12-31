<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\TextedCode;
use App\Domain\Account\VerificationCodes;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Domain\Notification\SmsEventSwitch;
use App\Models\User;

/**
 * Issues and sends a mobile verification code (§5.1).
 *
 * Sending is throttled: without a cooldown, "resend" becomes a way to send
 * someone dozens of texts, at Banij's cost, from a form that needs no login.
 */
class SendMobileVerificationCode
{
    public const PURPOSE = 'mobile';

    public function __construct(
        protected VerificationCodes $codes,
        protected TextedCode $text,
        protected SmsEventSwitch $smsEvents,
    ) {}

    /**
     * @throws ResendTooSoon
     * @throws SmsEventSwitchedOff when an administrator has switched these codes off
     * @throws CodeNotSent when the text could not go out
     */
    public function handle(User $user): void
    {
        // Asked before a code is issued, so a switched-off send spends no
        // code and no cooldown.
        if (! $this->smsEvents->isSwitchedOn(SmsEvent::MobileVerification->value)) {
            throw new SmsEventSwitchedOff(SmsEvent::MobileVerification);
        }

        $mobile = (string) $user->mobile;

        if (! $this->codes->canIssue(self::PURPOSE, $mobile)) {
            throw ResendTooSoon::wait(
                $this->codes->secondsUntilResend(self::PURPOSE, $mobile)
            );
        }

        $this->text->send(self::PURPOSE, $mobile, $mobile, $user);
    }
}
