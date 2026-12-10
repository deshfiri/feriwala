<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * Where a delivery charge stands (D55). What a charge is never changes; only
 * this moves: outstanding → settled, recoverable → recovered, anything → reversed.
 */
enum DeliveryChargeStatus: string
{
    use HasTranslatedLabel;

    /** Banij's own cost: accounting only. */
    case Recorded = 'recorded';
    /** Debited from the Partner's wallet. */
    case Posted = 'posted';
    /** Owed by the Partner: the wallet could not cover it and is never forced negative. */
    case Outstanding = 'outstanding';
    /** An outstanding charge later collected from the wallet. */
    case Settled = 'settled';
    /** Owed by the customer or the courier. */
    case Recoverable = 'recoverable';
    /** The customer or courier paid it. */
    case Recovered = 'recovered';
    /** Answered by a reversal row. */
    case Reversed = 'reversed';

    /** Whether the charge still stands as a cost. */
    public function stands(): bool
    {
        return $this !== self::Reversed;
    }

    public function tone(): string
    {
        return match ($this) {
            self::Posted, self::Settled, self::Recorded, self::Recovered => 'success',
            self::Outstanding, self::Recoverable => 'warning',
            self::Reversed => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'delivery_charge_status';
    }
}
