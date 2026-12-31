<?php

namespace App\Notifications\Supplier;

use App\Domain\Account\SuspensionNotice;
use App\Domain\Supplier\SupplierNotificationLink;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Shared shape for every Supplier-domain notification (D25).
 *
 * Mirrors `lang/en/notification.php`'s `events` convention already
 * established for the Client/Partner notifications: the database channel
 * stores only the event key plus its own fields, so a notification sent in
 * English reads in Bangla once the Supplier switches language, and the mail
 * channel pulls the same title/description rather than hardcoding English —
 * `->locale()` is set by the caller from the Supplier's own `locale` column,
 * since a queued mail job otherwise loses the request's locale entirely.
 *
 * Only a reviewer's own note is ever shown — never the internal reason a
 * decision was recorded with (§7.3-equivalent).
 */
abstract class SupplierLifecycleNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly ?string $note = null,
    ) {}

    /**
     * The `notification.events.*` key this notification reads its wording
     * from, e.g. `supplier.approved`.
     */
    abstract protected function eventKey(): string;

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(self::line($this->eventKey(), 'title'))
            ->line(self::description($this->eventKey(), $this->extra()));

        if ($this->note !== null && trim($this->note) !== '') {
            $message->line($this->note);
        }

        $button = $this->mailButton();

        if ($button !== null) {
            $message->action($button[0], $button[1]);
        }

        return $message;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->eventKey(),
            'note' => $this->note,
            ...$this->extra(),
        ];
    }

    /**
     * The wording for one event, in the active locale unless another is given.
     *
     * The whole `events` array is fetched and indexed rather than asking the
     * translator for `notification.events.supplier.approved.title`: event
     * names contain dots, so the translator would look for a nested
     * `supplier` array that does not exist and quietly return the key —
     * exactly what `RecentNotifications::line()` already guards against.
     */
    public static function line(string $event, string $part, ?string $locale = null): string
    {
        $events = __('notification.events', [], $locale);

        $line = is_array($events) ? ($events[$event][$part] ?? null) : null;

        return is_string($line) ? $line : $event;
    }

    /**
     * What one event says happened, in the active locale: with its amount in it where the
     * event carries one and its wording has a line for that, as the Partner's bell does.
     *
     * @param  array<string, mixed>  $data  a stored notification's data
     */
    public static function description(string $event, array $data): string
    {
        $opensAt = SuspensionNotice::opensAt($data);

        if ($opensAt !== null) {
            return $opensAt;
        }

        $amount = is_array($data['amount'] ?? null) ? ($data['amount']['formatted'] ?? null) : null;

        if (is_string($amount)) {
            $line = self::line($event, 'description_amount');

            if ($line !== $event) {
                return str_replace(':amount', $amount, $line);
            }
        }

        return self::line($event, 'description');
    }

    /**
     * The button the email ends with: signing in to the Supplier panel, unless
     * an event needs somewhere else. Null for none.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function mailButton(): ?array
    {
        $link = SupplierNotificationLink::for(['event' => $this->eventKey(), ...$this->extra()]);

        return [__('supplier.mail.open_panel'), $link ?? route('supplier.dashboard')];
    }

    /**
     * Event-specific fields beyond `event` and `note`.
     *
     * @return array<string, mixed>
     */
    protected function extra(): array
    {
        return [];
    }
}
