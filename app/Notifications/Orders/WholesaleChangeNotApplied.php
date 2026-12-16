<?php

namespace App\Notifications\Orders;

use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A business paid online for a change to its wholesale order that could no
 * longer be made (D71): the order is as it was, and the money is in its wallet.
 */
class WholesaleChangeNotApplied extends Notification implements ShouldQueue
{
    use Queueable;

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
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return ['event' => 'orders.wholesale_change_returned', 'order' => $this->order, 'reference' => $this->reference, 'amount' => $this->amount];
    }
}
