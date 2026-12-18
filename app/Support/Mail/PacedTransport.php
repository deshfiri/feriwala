<?php

namespace App\Support\Mail;

use Illuminate\Cache\RateLimiter;
use Illuminate\Support\Sleep;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Sends through a mail server no faster than it accepts (2026-12-18).
 *
 * The provider takes a few emails a second and refuses the rest with "452
 * Messages per second limit exceeded". Banij did not pace its email, so a
 * notice to several staff at once lost all but the first two, and the failed
 * jobs filled System health.
 *
 * Every send first takes one of the server's slots for the current second.
 * The count lives in the rate limiter's store (Redis in production), so every
 * queue worker shares it. With none free it waits for the next second. If
 * the server still says "too many" (another app on the same account, a window
 * that does not line up with ours) it waits and tries again a few times
 * instead of dropping the email. A daily limit is not waited out: seconds
 * would not help, so that error goes straight back.
 */
class PacedTransport implements TransportInterface
{
    /** Seconds to wait before each new try after the server says "too many". */
    public const RETRY_WAITS = [1, 2, 4];

    /** The longest an email waits for a slot before it is sent anyway, and the server decides. */
    public const MOST_SECONDS_WAITING = 30;

    public function __construct(
        protected TransportInterface $transport,
        protected RateLimiter $limiter,
        protected string $server,
        protected int $perSecond,
    ) {}

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        $waits = [0, ...self::RETRY_WAITS];

        foreach ($waits as $try => $wait) {
            if ($wait > 0) {
                Sleep::for($wait)->seconds();
            }

            $this->waitForSlot();

            try {
                return $this->transport->send($message, $envelope);
            } catch (TransportExceptionInterface $exception) {
                if (! self::isTooFast($exception) || $try === array_key_last($waits)) {
                    throw $exception;
                }
            }
        }

        return null;
    }

    /**
     * The server refused for now because of how fast mail arrives: a 4xx
     * answer that is not about the day's total.
     */
    public static function isTooFast(TransportExceptionInterface $exception): bool
    {
        return in_array($exception->getCode(), [421, 450, 451, 452], true)
            && ! str_contains(strtolower($exception->getMessage()), 'daily');
    }

    protected function waitForSlot(): void
    {
        if ($this->perSecond < 1) {
            return;
        }

        $key = 'mail-pace:'.$this->server;

        for ($waited = 0; $waited < self::MOST_SECONDS_WAITING * 5; $waited++) {
            if ($this->limiter->hit($key, 1) <= $this->perSecond) {
                return;
            }

            Sleep::for(200)->milliseconds();
        }
    }

    public function __toString(): string
    {
        return (string) $this->transport;
    }
}
