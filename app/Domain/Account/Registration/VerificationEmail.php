<?php

namespace App\Domain\Account\Registration;

use App\Domain\Account\Exceptions\ResendTooSoon;
use App\Domain\Account\Exceptions\TooManyCodes;
use App\Domain\Account\VerificationCodes;
use App\Models\User;
use App\Notifications\Account\VerifyEmailAddress;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Notifications\AnonymousNotifiable;
use Throwable;

/**
 * The email that verifies an address (D152): a link and a code in one message.
 * Either one is enough, both work for the same time, and using one ends both.
 *
 * It goes out after the page has been answered, so nobody waits for the mail
 * server. A message that could not be sent is remembered: the page says so and
 * offers another at once instead of waiting for a code that is not coming.
 */
class VerificationEmail
{
    public const MINUTES = 60;

    /** Whoever asks, one address is not written to more often than this. */
    public const PER_HOUR = 8;

    public function __construct(
        protected VerificationCodes $codes,
        protected RateLimiter $limiter,
        protected Cache $cache,
    ) {}

    /**
     * @throws ResendTooSoon
     * @throws TooManyCodes
     */
    public function assertMaySend(string $purpose, string $identifier, string $email): void
    {
        if (! $this->codes->canIssue($purpose, $identifier)) {
            throw ResendTooSoon::wait($this->codes->secondsUntilResend($purpose, $identifier));
        }

        if ($this->limiter->tooManyAttempts($this->budget($email), self::PER_HOUR)) {
            throw new TooManyCodes($this->limiter->availableIn($this->budget($email)));
        }
    }

    /**
     * @param  User|AnonymousNotifiable  $reader  who has the address, whether they have a login yet or not
     */
    public function send(string $purpose, string $identifier, object $reader, string $link, string $locale): void
    {
        $email = (string) ($reader instanceof User ? $reader->email : $reader->routeNotificationFor('mail'));

        $this->limiter->hit($this->budget($email), 3600);
        $this->cache->forget($this->undeliveredKey($purpose, $identifier));

        $code = $this->codes->issue($purpose, $identifier, self::MINUTES * 60);

        defer(function () use ($purpose, $identifier, $reader, $link, $locale, $code): void {
            try {
                $reader->notify((new VerifyEmailAddress($code, $link))->locale($locale));
            } catch (Throwable $exception) {
                report($exception);

                // Nobody has this code, so it must not hold up the next one.
                $this->codes->forget($purpose, $identifier);
                $this->cache->put($this->undeliveredKey($purpose, $identifier), true, self::MINUTES * 60);
            }
        })->always();
    }

    public function wasNotDelivered(string $purpose, string $identifier): bool
    {
        return (bool) $this->cache->get($this->undeliveredKey($purpose, $identifier));
    }

    protected function budget(string $email): string
    {
        return 'verification-email:'.hash('sha256', mb_strtolower($email));
    }

    protected function undeliveredKey(string $purpose, string $identifier): string
    {
        return 'verification-email-undelivered:'.$purpose.':'.hash('sha256', $identifier);
    }
}
