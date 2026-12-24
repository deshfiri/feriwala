<?php

namespace App\Notifications\Wallet;

use App\Domain\Order\Models\PartnerPayable;
use App\Support\Money\Money;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * What a Partner owes was raised, partly recovered, settled or undone: for a
 * sale below its wholesale price (D72), or a due Banij added by hand (D122),
 * which has wording of its own. References and amounts only.
 */
class PartnerPayableUpdated extends Notification implements ShouldQueue
{
    use Queueable;

    public const RAISED = 'raised';

    public const PARTLY_RECOVERED = 'partly_recovered';

    public const SETTLED = 'settled';

    public const REVERSED = 'reversed';

    /** Staff set it to a new amount (D126). */
    public const ADJUSTED = 'adjusted';

    /** Staff cancelled it (D126): everything paid is back in the wallet. */
    public const CANCELLED = 'cancelled';

    public readonly string $payable;

    public readonly string $reference;

    /** A due Banij added by hand (D122), rather than one a sale raised. */
    public readonly bool $manual;

    /** @var array<string, mixed> */
    public readonly array $amount;

    public function __construct(PartnerPayable $payable, public readonly string $outcome, Money $amount)
    {
        $this->payable = $payable->public_id;
        $this->reference = $payable->reference;
        $this->manual = $payable->isManual();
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
        return ['event' => ($this->manual ? 'wallet.due_' : 'wallet.payable_').$this->outcome, 'payable' => $this->payable, 'reference' => $this->reference, 'amount' => $this->amount];
    }
}
