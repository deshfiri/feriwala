<?php

namespace App\Notifications\Orders;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderRevision;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A business's paid wholesale order was changed, by Banij or by itself (D71):
 * what it comes to now, and what was taken from or returned to its wallet.
 *
 * References and amounts only — never the reason, a staff note or an address.
 */
class WholesaleOrderChanged extends Notification implements ShouldQueue
{
    use Queueable;

    public readonly string $order;

    public readonly string $reference;

    public readonly string $outcome;

    /** @var array<string, mixed> */
    public readonly array $amount;

    /** @var array<string, mixed> */
    public readonly array $total;

    public function __construct(Order $order, OrderRevision $revision)
    {
        $difference = $revision->total_difference;

        $this->order = $order->public_id;
        $this->reference = $order->reference;
        $this->outcome = $revision->payment_consequence->value;
        $this->amount = ($difference->isNegative() ? $difference->negated() : $difference)->jsonSerialize();
        $this->total = $revision->total_after->jsonSerialize();
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'event' => match ($this->outcome) {
                'wallet_charged', 'paid_online' => 'orders.wholesale_changed_more',
                'wallet_refunded' => 'orders.wholesale_changed_less',
                default => 'orders.wholesale_changed',
            },
            'order' => $this->order,
            'reference' => $this->reference,
            'amount' => $this->amount,
            'total' => $this->total,
        ];
    }
}
