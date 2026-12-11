<?php

namespace App\Notifications\Account;

use App\Support\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An order could not be taken because a Conditional account's wallet did not
 * cover its wholesale price and delivery charge. Sent at most once an hour per
 * account: the shopper was only told the shop could not take the order.
 */
class OrderRefusedForWalletBalance extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly Money $required,
        public readonly Money $available,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('wallet.order_refused.subject'))
            ->line(__('wallet.order_refused.body', [
                'required' => $this->required->format(),
                'available' => $this->available->format(),
            ]))
            ->action(__('wallet.order_refused.action'), route('wallet.top-up.create'));
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => 'wallet.order_refused',
            'required' => $this->required->jsonSerialize(),
            'available' => $this->available->jsonSerialize(),
        ];
    }
}
