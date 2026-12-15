<?php

namespace App\Domain\Order\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * Where a change a business asked for, and could not pay from its wallet at
 * once, stands (D70). Until it is applied nothing on the order has moved.
 */
enum WholesaleChangeStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    /** Kept as asked while the business adds money to its wallet. */
    case Saved = 'saved';

    /** Sent to the payment gateway; applied when the money arrives. */
    case AwaitingPayment = 'awaiting_payment';

    case Applied = 'applied';

    case Cancelled = 'cancelled';

    case Expired = 'expired';

    /** Paid, but the order could no longer take it: the money went to the wallet. */
    case Refunded = 'refunded';

    /**
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Saved => [self::Applied, self::Cancelled, self::Expired],
            self::AwaitingPayment => [self::Applied, self::Cancelled, self::Expired, self::Refunded],
            default => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this->transitionsTo() === [];
    }

    /** @return list<string> */
    public static function open(): array
    {
        return [self::Saved->value, self::AwaitingPayment->value];
    }

    protected static function statusLabelGroup(): string
    {
        return 'wholesale_change';
    }
}
