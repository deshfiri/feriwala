<?php

namespace App\Domain\Website\Customers;

use App\Domain\Account\VerificationCodes;
use App\Domain\Website\Models\Website;
use App\Notifications\Website\StorefrontVerificationCode;
use App\Support\Localization\Locale;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Str;

/**
 * The codes a website's customer types to prove they own a mobile number or an
 * email (D53): six digits, five minutes, five tries, one resend a minute
 * ({@see VerificationCodes}).
 *
 * Bound to the website, the channel and the normalised number or email: a code
 * sent by one shop never proves anything on another. Sent in the shop's name,
 * by SMS charged to the shop's owner like its other SMS (D42), or by email.
 * Nothing here says whether the number or email belongs to a customer.
 */
class CustomerVerificationCodes
{
    public function __construct(
        protected VerificationCodes $codes,
    ) {}

    /**
     * Seconds before another code may be sent to this number or email; 0 = now.
     *
     * @param  'mobile'|'email'  $channel
     */
    public function secondsUntilResend(Website $website, string $channel, string $to): int
    {
        return $this->codes->secondsUntilResend($this->purpose($website, $channel), $to);
    }

    /**
     * Send a new code. The caller has checked {@see self::secondsUntilResend()}.
     *
     * @param  'mobile'|'email'  $channel  `$to` is the normalised number (E.164) or email
     */
    public function send(Website $website, string $channel, string $to, Locale $language): void
    {
        $code = $this->codes->issue($this->purpose($website, $channel), $to);

        (new AnonymousNotifiable)
            ->route($channel === 'email' ? 'mail' : 'sms', $to)
            ->notify(new StorefrontVerificationCode(
                channel: $channel === 'email' ? 'mail' : 'sms',
                shop: (string) $website->name,
                code: $code,
                minutes: intdiv(VerificationCodes::TTL_SECONDS, 60),
                businessAccountId: (int) $website->business_account_id,
                websiteId: (int) $website->id,
                language: $language,
                requestId: (string) Str::uuid(),
            ));
    }

    /**
     * Whether `$code` is the one sent to this number or email by this website.
     * A right code is used up.
     *
     * @param  'mobile'|'email'  $channel
     */
    public function check(Website $website, string $channel, string $to, string $code): bool
    {
        return preg_match('/^\d{4,8}$/', $code) === 1
            && $this->codes->verify($this->purpose($website, $channel), $to, $code);
    }

    protected function purpose(Website $website, string $channel): string
    {
        return 'storefront-customer:'.$website->id.':'.($channel === 'email' ? 'email' : 'mobile');
    }
}
