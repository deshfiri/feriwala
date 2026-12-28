<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Models\Payment;

/**
 * What a manual settlement did.
 *
 * `changed` is false when the payment was already settled — a second press of
 * the button — so the caller can say so instead of claiming a new settlement.
 *
 * `wentBack` says what became of the money when its order had been cancelled, as it buys
 * nothing any more (D146); null for a payment that counted for what it was for.
 */
class ManualSettlement
{
    public const GATEWAY_VERIFIED = 'gateway_verified';

    public const MANUAL_OVERRIDE = 'manual_override';

    public const ALREADY_SETTLED = 'already_settled';

    /** In the wallet of the business that paid for the order. */
    public const RETURNED = 'returned';

    /** A refund is open for staff to send back to the shop's customer. */
    public const REFUND_OPENED = 'refund_opened';

    /** It could not go back just now; the sweep tries again. */
    public const RETURN_WAITING = 'return_waiting';

    public function __construct(
        public readonly Payment $payment,
        public readonly bool $changed,
        public readonly string $basis,
        public readonly ?string $wentBack = null,
    ) {}
}
