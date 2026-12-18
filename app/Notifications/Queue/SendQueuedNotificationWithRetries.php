<?php

namespace App\Notifications\Queue;

use App\Support\Mail\PacedTransport;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\Notification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Attributes\Tries;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

/**
 * Every queued notification, tried again after a pause before it counts as
 * failed (2026-12-18).
 *
 * Laravel tried a notification once, or as often as the worker's --tries said
 * with no pause between. A mail server or Redis that was gone for a moment
 * turned straight into a failed job that somebody had to clear by hand. Bound
 * in place of the framework's job, so all of Banij's notifications get it
 * without each one saying so: tried {@see self::TRIES} times in all, waiting
 * {@see self::WAITS} seconds between. A notification that sets its own tries or
 * backoff keeps them.
 *
 * Waiting cannot fix everything. A mail server that refuses for good (a wrong
 * password, an address it will not take, the day's limit reached) fails the
 * job on the first try, so System health shows it at once instead of after
 * twenty minutes of pointless retries.
 */
class SendQueuedNotificationWithRetries extends SendQueuedNotifications
{
    /** Tries in all, the first included. */
    public const TRIES = 4;

    /** Seconds to wait before the second, third and fourth tries. */
    public const WAITS = [60, 300, 900];

    /**
     * @param  mixed  $notifiables
     * @param  Notification  $notification
     * @param  array<int, string>|null  $channels
     */
    public function __construct($notifiables, $notification, ?array $channels = null)
    {
        parent::__construct($notifiables, $notification, $channels);

        $tries = $this->getAttributeValue($notification, Tries::class, 'tries');
        $this->tries = is_int($tries) ? $tries : self::TRIES;
    }

    public function handle(ChannelManager $manager)
    {
        try {
            parent::handle($manager);
        } catch (TransportExceptionInterface $exception) {
            if (! self::refusedForGood($exception)) {
                throw $exception;
            }

            $this->fail($exception);
        }
    }

    /**
     * @return array<int, int>|int|null
     */
    public function backoff()
    {
        return parent::backoff() ?? self::WAITS;
    }

    /**
     * The mail server answered and said no in a way waiting will not change:
     * a 5xx answer, or the day's limit. Not a connection that failed (no
     * answer at all, code 0) and not "too many a second".
     */
    public static function refusedForGood(TransportExceptionInterface $exception): bool
    {
        if (PacedTransport::isTooFast($exception)) {
            return false;
        }

        return $exception->getCode() >= 500
            || str_contains(strtolower($exception->getMessage()), 'daily');
    }
}
