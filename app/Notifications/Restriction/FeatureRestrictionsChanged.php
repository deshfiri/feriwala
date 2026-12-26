<?php

namespace App\Notifications\Restriction;

use App\Domain\Restriction\RestrictionNotice;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Route;
use Ramsey\Uuid\Uuid;

/**
 * Tells a partner's owner, or a vendor, that features of their account were
 * restricted, extended, changed, removed or ran out (D137).
 *
 * Not optional, as a suspension is not (D20): losing part of the account
 * without being told is the case for a notice nobody can switch off. One per
 * change however many features it covers. Only the features and when each
 * ends are sent, never the reason staff gave. The database row keeps only the
 * event and the feature keys, so the bell words it in the reader's language.
 */
class FeatureRestrictionsChanged extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{id: string, feature: string, ends_at: string|null}>  $items
     */
    public function __construct(
        public readonly string $event,
        public readonly array $items,
        public readonly bool $forVendor = false,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    /**
     * The same change told to the same person writes one row, however often
     * it is sent.
     */
    public function dedupeId(Model $recipient): string
    {
        $key = collect($this->items)
            ->map(fn (array $item) => $item['id'].'@'.($item['ends_at'] ?? '-'))
            ->sort()
            ->implode(',');

        $who = $recipient->public_id ?? $recipient->getKey();

        return Uuid::uuid5(Uuid::NAMESPACE_URL, "feriwala:{$this->event}:{$key}:{$who}")->toString();
    }

    public function toMail(object $notifiable): MailMessage
    {
        $data = $this->toArray($notifiable);

        $message = (new MailMessage)
            ->subject(RestrictionNotice::title($this->event))
            ->line((string) RestrictionNotice::description($data));

        if ($this->event !== 'restriction.removed' && $this->event !== 'restriction.expired') {
            $message->line(__('restriction.mail.help'));
        }

        return $message->action(__('restriction.mail.contact'), $this->supportUrl());
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => $this->event,
            'restrictions' => $this->items,
        ];
    }

    protected function supportUrl(): string
    {
        if (! $this->forVendor) {
            return route('support.create');
        }

        return Route::has('supplier.support.create') ? route('supplier.support.create') : route('supplier.dashboard');
    }
}
