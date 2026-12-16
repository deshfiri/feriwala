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

    /** The sale it came from was undone: nothing is owed, and what was taken went back. */
    case Reversed = 'reversed';

    /**
     * A paid one opens again only by being undone in part or whole.
     *
     * @return array<int, self>
     */
    public function transitionsTo(): array
    {
        return match ($this) {
            self::Pending => [self::PartiallyPaid, self::Paid, self::Reversed],
            self::PartiallyPaid => [self::Paid, self::Pending, self::Reversed],
            self::Paid => [self::Reversed],
            self::Reversed => [],
        };
    }

    public function isTerminal(): bool
    {
        return $this === self::Reversed;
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
        };
    }

    protected static function statusLabelGroup(): string
    {
        return 'partner_payable';
    }
}
