<?php

namespace App\Notifications\Orders;

use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A business's payment arrived after its wholesale order had been cancelled (D146):
 * the order stays cancelled, and the money is in its wallet.
 *
 * By email too. They paid for goods that are not coming, and may have left the page
 * before the payment was confirmed.
 */
class LateOrderPaymentReturned extends Notification implements ShouldQueue
{
    use Queueable;

    public const EVENT = 'orders.late_payment_returned';

    public readonly string $order;

    public readonly string $reference;

    /** @var array<string, mixed> */
    public readonly array $amount;

    public function __construct(Order $order, Money $amount)
    {
        $this->order = $order->public_id;
        $this->reference = $order->reference;
        $this->amount = $amount->jsonSerialize();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The event's name has dots in it, so its wording is looked up in the list.
        /** @var array<string, string> $wording */
        $wording = __('notification.events')[self::EVENT];

        return (new MailMessage)
            ->subject($wording['title'])
            ->line(str_replace(':amount', (string) $this->amount['formatted'], $wording['description_amount']))
            ->line(__('notification.reference', ['reference' => $this->reference]))
            ->action(__('wallet.top_up.result.to_wallet'), route('wallet.show'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['event' => self::EVENT, 'order' => $this->order, 'reference' => $this->reference, 'amount' => $this->amount];
    }
}
