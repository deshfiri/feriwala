<?php

namespace App\Domain\SupportTicket\Jobs;

use App\Domain\Notification\Channels\SmsChannel;
use App\Domain\SupportTicket\Actions\ComposeSupportTicketUpdate;
use App\Domain\SupportTicket\Enums\SupportDeliveryStatus;
use App\Domain\SupportTicket\Models\SupportNotificationDelivery;
use App\Notifications\Support\SupportTicketUpdateMail;
use App\Notifications\Support\SupportTicketUpdateSms;
use App\Support\Localization\Locale;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one email or SMS about a ticket and writes down how it went.
 *
 *   - Claims its row first (pending → sending), so two workers never send the
 *     same thing; a row stuck in "sending" by a worker that died is taken
 *     again after a while.
 *   - A failure goes back to pending and is tried again after a minute, then
 *     five; the third failure is final and the row says why.
 *   - An SMS is handed to the `sms` channel, which keeps its own one-per-update
 *     record and retries the provider; this row links to it.
 */
class DeliverSupportTicketNotification implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300];

    /** How long a "sending" row may sit before another worker may take it. */
    public const STALE_MINUTES = 10;

    public function __construct(public readonly int $deliveryId) {}

    public function handle(ComposeSupportTicketUpdate $compose, SmsChannel $sms): void
    {
        if (! $this->claim()) {
            return;
        }

        /** @var SupportNotificationDelivery $delivery */
        $delivery = SupportNotificationDelivery::query()
            ->with(['ticket', 'user', 'supplier', 'agent', 'message'])
            ->findOrFail($this->deliveryId);

        // A partner's member, or the vendor for a vendor's ticket (D137).
        $recipient = $delivery->recipientModel();

        if ($recipient === null || blank($delivery->recipient)) {
            $this->finish($delivery, SupportDeliveryStatus::Skipped, __('support.deliveries.no_recipient'));

            return;
        }

        try {
            $locale = Locale::parse($recipient->locale ?? null)->value;

            if ($delivery->channel === SupportNotificationDelivery::MAIL) {
                $update = $this->in($locale, fn () => $compose->mail($delivery, $recipient));
                Notification::sendNow($recipient, (new SupportTicketUpdateMail($update))->locale($locale));

                $this->finish($delivery, SupportDeliveryStatus::Sent);

                return;
            }

            $body = $this->in($locale, fn () => $compose->sms($delivery, $recipient));
            $record = $sms->send($recipient, new SupportTicketUpdateSms($body, Locale::parse($locale), $delivery->dedupe_key));

            $record === null
                ? $this->finish($delivery, SupportDeliveryStatus::Skipped, __('support.deliveries.no_sms'))
                : $this->finish($delivery, SupportDeliveryStatus::Sent, null, $record->id);
        } catch (Throwable $e) {
            $this->failedAttempt($delivery, $e);
        }
    }

    /**
     * Gave up for a reason the job could not catch itself (a timeout, a worker
     * that ran out of memory): the row must not stay pending for ever.
     */
    public function failed(?Throwable $exception): void
    {
        SupportNotificationDelivery::query()
            ->whereKey($this->deliveryId)
            ->whereIn('status', [SupportDeliveryStatus::Pending, SupportDeliveryStatus::Sending])
            ->update([
                'status' => SupportDeliveryStatus::Failed,
                'error' => $exception === null ? null : Str::limit($exception->getMessage(), 1000),
                'failed_at' => CarbonImmutable::now(),
            ]);
    }

    protected function claim(): bool
    {
        return SupportNotificationDelivery::query()
            ->whereKey($this->deliveryId)
            ->where(fn ($query) => $query
                ->where('status', SupportDeliveryStatus::Pending)
                ->orWhere(fn ($stale) => $stale
                    ->where('status', SupportDeliveryStatus::Sending)
                    ->where('updated_at', '<', CarbonImmutable::now()->subMinutes(self::STALE_MINUTES))))
            ->update([
                'status' => SupportDeliveryStatus::Sending,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => CarbonImmutable::now(),
            ]) === 1;
    }

    protected function failedAttempt(SupportNotificationDelivery $delivery, Throwable $e): void
    {
        $error = Str::limit($e->getMessage(), 1000);
        // The claim already counted this attempt.
        $final = $delivery->attempts >= $this->tries;

        SupportNotificationDelivery::query()->whereKey($delivery->id)->update([
            'status' => $final ? SupportDeliveryStatus::Failed : SupportDeliveryStatus::Pending,
            'error' => $error,
            'failed_at' => $final ? CarbonImmutable::now() : null,
        ]);

        report($e);

        if (! $final) {
            $this->release($this->backoff[$delivery->attempts - 1] ?? 300);
        }
    }

    protected function finish(SupportNotificationDelivery $delivery, SupportDeliveryStatus $status, ?string $error = null, ?int $smsId = null): void
    {
        SupportNotificationDelivery::query()->whereKey($delivery->id)->update([
            'status' => $status,
            'error' => $error,
            'sms_message_id' => $smsId,
            'sent_at' => $status === SupportDeliveryStatus::Sent ? CarbonImmutable::now() : null,
        ]);
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    protected function in(string $locale, callable $callback): mixed
    {
        $previous = App::getLocale();
        App::setLocale($locale);

        try {
            return $callback();
        } finally {
            App::setLocale($previous);
        }
    }
}
