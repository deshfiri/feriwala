<?php

namespace App\Domain\Account;

use App\Domain\Account\Exceptions\CodeNotSent;
use App\Domain\Notification\Enums\SmsEvent;
use App\Integrations\Sms\Contracts\SmsProvider;
use App\Integrations\Sms\Data\SmsMessage;
use App\Integrations\Sms\Exceptions\SmsProviderUnavailable;
use App\Models\User;
use App\Support\Localization\Locale;
use Illuminate\Contracts\Translation\Translator;

/**
 * Issues a verification code and texts it, in the reader's own language (D6).
 *
 * A code that never left is taken back, and its wait with it: nobody has it, so
 * it must not hold up the next one.
 */
class TextedCode
{
    public function __construct(
        protected VerificationCodes $codes,
        protected SmsProvider $sms,
        protected Translator $translator,
    ) {}

    /**
     * @param  string  $mobile  E.164
     *
     * @throws CodeNotSent
     */
    public function send(string $purpose, string $identifier, string $mobile, User $reader): void
    {
        $locale = Locale::parse($reader->locale);
        $code = $this->codes->issue($purpose, $identifier);

        try {
            $result = $this->sms->send(new SmsMessage(
                to: $mobile,
                body: $this->translator->get('sms.templates.mobile_verification', ['code' => $code], $locale->value),
                locale: $locale,
                event: SmsEvent::MobileVerification->value,
                userId: $reader->id,
            ));
        } catch (SmsProviderUnavailable $unavailable) {
            throw $this->notSent($purpose, $identifier, new CodeNotSent($unavailable->getMessage(), previous: $unavailable));
        }

        if (! $result->accepted) {
            throw $this->notSent($purpose, $identifier, new CodeNotSent('The SMS provider refused a verification code: '.($result->error ?? 'no reason given')));
        }
    }

    protected function notSent(string $purpose, string $identifier, CodeNotSent $failure): CodeNotSent
    {
        $this->codes->forget($purpose, $identifier);
        report($failure);

        return $failure;
    }
}
