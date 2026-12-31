<?php

namespace App\Domain\Account\Actions;

use App\Domain\Account\Exceptions\OnboardingRefused;
use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Models\BusinessAccount;
use App\Domain\Account\VerificationCodes;
use App\Domain\Audit\Actions\RecordAuditLog;
use App\Domain\Audit\Data\AuditEntry;
use App\Domain\Notification\Enums\SmsEvent;
use App\Domain\Notification\Exceptions\SmsEventSwitchedOff;
use App\Domain\Notification\SmsEventSwitch;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Notifications\Account\BusinessEmailConfirmation;
use App\Support\Localization\Locale;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;

/**
 * A business mobile or email of its own, proved by a code by SMS or a link by
 * email (D113), and then written on the account with when. Nothing needs it any
 * more: Business setup takes one as it is typed (D153). Kept for the mobile
 * app, whose published contract has it.
 */
class VerifyBusinessContact
{
    public const MOBILE_PURPOSE = 'business-mobile';

    public const LINK_MINUTES = 60;

    public function __construct(
        protected VerificationCodes $codes,
        protected SmsProvider $sms,
        protected SmsEventSwitch $smsEvents,
        protected Translator $translator,
        protected RecordAuditLog $audit,
    ) {}

    /**
     * @param  string  $mobile  E.164
     *
     * @throws ResendTooSoon
     * @throws SmsEventSwitchedOff
     */
    public function sendMobileCode(BusinessAccount $account, string $mobile): void
    {
        if (! $this->smsEvents->isSwitchedOn(SmsEvent::MobileVerification->value)) {
            throw new SmsEventSwitchedOff(SmsEvent::MobileVerification);
        }

        $identifier = $this->identifier($account, $mobile);

        if (! $this->codes->canIssue(self::MOBILE_PURPOSE, $identifier)) {
            throw ResendTooSoon::wait($this->codes->secondsUntilResend(self::MOBILE_PURPOSE, $identifier));
        }

        $code = $this->codes->issue(self::MOBILE_PURPOSE, $identifier);
        $owner = $account->owner;
        $locale = Locale::parse($owner?->locale);

        $this->sms->send(new SmsMessage(
            to: $mobile,
            body: $this->translator->get('sms.templates.mobile_verification', ['code' => $code], $locale->value),
            locale: $locale,
            event: SmsEvent::MobileVerification->value,
            userId: $owner?->id,
        ));
    }

    /**
     * @throws OnboardingRefused when the code is wrong, used up or expired
     */
    public function confirmMobile(BusinessAccount $account, string $mobile, string $code): void
    {
        if (! $this->codes->verify(self::MOBILE_PURPOSE, $this->identifier($account, $mobile), trim($code))) {
            throw OnboardingRefused::because('code_wrong', 'code');
        }

        $account->forceFill(['business_mobile' => $mobile, 'business_mobile_verified_at' => now()])->save();

        $this->audited($account, 'onboarding.business_mobile_verified');
    }

    /**
     * Sends the link. One a minute for each address, and only to an address
     * nobody on Banij signs in with but the owner.
     *
     * @throws ResendTooSoon
     */
    public function sendEmailLink(BusinessAccount $account, string $email): void
    {
        $email = mb_strtolower(trim($email));
        $key = 'business-email-link:'.$account->id.':'.sha1($email);

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw ResendTooSoon::wait(RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key, 60);

        $link = URL::temporarySignedRoute('onboarding.business.email.confirm', now()->addMinutes(self::LINK_MINUTES), [
            'business' => $account->public_id,
            'email' => $email,
        ]);

        Notification::route('mail', $email)->notify(new BusinessEmailConfirmation($link, (string) $account->name));
    }

    /** The link was opened: the address is the account's, proved now. */
    public function confirmEmail(BusinessAccount $account, string $email): void
    {
        $account->forceFill(['business_email' => mb_strtolower(trim($email)), 'business_email_verified_at' => now()])->save();

        $this->audited($account, 'onboarding.business_email_verified');
    }

    protected function identifier(BusinessAccount $account, string $mobile): string
    {
        return $account->id.':'.$mobile;
    }

    protected function audited(BusinessAccount $account, string $action): void
    {
        $this->audit->handle(new AuditEntry(
            action: $action,
            actorId: $account->owner?->id,
            auditableType: BusinessAccount::class,
            auditableId: $account->id,
            // That it was proved, never the number or address.
            after: ['verified' => true],
            accountId: $account->id,
            module: 'account',
        ));
    }
}
