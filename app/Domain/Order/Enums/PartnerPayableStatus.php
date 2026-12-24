<?php

namespace App\Domain\Order\Enums;

use App\Support\StateMachine\TransitionableState;
use App\Support\Status\HasTranslatedLabel;

/**
 * Where what a Partner owes for a sale stands (D72).
 */
enum PartnerPayableStatus: string implements TransitionableState
{
    use HasTranslatedLabel;

    case Pending = 'pending';
    case PartiallyPaid = 'partially_paid';
    case Paid = 'paid';

    /**
     * Nothing is owed and what was taken went back: the sale it came from was
     * undone, or staff set it to nothing (D125), which can still be raised again.
     */
    case Reversed = 'reversed';

    /** Cancelled by staff (D125): nothing owed, everything paid given back, and final. */
    case Cancelled = 'cancelled';

    /**
     * A paid one opens again by being undone in part, or raised by staff; one
     * set to nothing opens again when staff raise it (D125). Cancelled is final.
     *
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Pending => [self::PartiallyPaid, self::Paid, self::Reversed, self::Cancelled],
            self::PartiallyPaid => [self::Paid, self::Pending, self::Reversed, self::Cancelled],
            self::Paid => [self::Reversed, self::PartiallyPaid, self::Pending, self::Cancelled],
            self::Reversed => [self::Pending, self::PartiallyPaid, self::Paid, self::Cancelled],
            self::Cancelled => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Cancelled;
    }

    /** Whether some of it is still owed. */
    public function isOwed(): bool
    {
        return in_array($this, [self::Pending, self::PartiallyPaid], true);
    }

    public function tone(): string
    {
        return match ($this) {
            self::Pending => 'warning',
            self::PartiallyPaid => 'info',
            self::Paid => 'success',
            self::Reversed => 'neutral',
            self::Cancelled => 'neutral',
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'partner_payable';
    }
}
