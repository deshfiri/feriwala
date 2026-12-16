<?php

namespace App\Domain\Order\Data;

use App\Support\Money\Money;

/**
 * What cancelling one held order would do, worked out without doing it.
 */
final readonly class HeldOrderCheck
{
    /**
     * @param  string|null  $blocker  why it cannot be cancelled now, in words; null when it can
     * @param  Money|null  $refund  what goes back to the business's wallet; null when nobody paid
     * @param  bool  $refundByStaff  a paid storefront order: it goes to Refund pending, for staff to decide
     * @param  int  $units  units put back
     */
    public function __construct(
        public ?string $blocker,
        public ?Money $refund,
        public bool $refundByStaff,
        public int $units,
    ) {}
}
