<?php

namespace App\Notifications\Wallet;

use App\Domain\Order\Models\PartnerPayable;
use App\Support\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * What a Partner owes for a sale below its wholesale price was raised, partly
 * recovered, settled or undone (D72). References and amounts only.
 */
class PartnerPayableUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    public const RAISED = 'raised';

    public const PARTLY_RECOVERED = 'partly_recovered';

    public const SETTLED = 'settled';

    public const REVERSED = 'reversed';

    public readonly string $payable;

    public readonly string $reference;

    /** @var array<string, mixed> */
    public readonly array $amount;

    public function __construct(PartnerPayable $payable, public readonly string $outcome, Money $amount)
    {
        $this->payable = $payable->public_id;
        $this->reference = $payable->reference;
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
        return ['event' => 'wallet.payable_'.$this->outcome, 'payable' => $this->payable, 'reference' => $this->reference, 'amount' => $this->amount];
    }
}
