<?php

namespace App\Domain\Order\Enums;

use App\Support\Status\HasTranslatedLabel;

/**
 * What an applied revision meant for the order's money (D38 "Payments").
 *
 *   - **None** — the total did not change.
 *   - **PaymentAmountUpdated** — nobody had paid yet; the waiting payment was
 *     re-recorded at the new total and the old gateway attempt discarded.
 *   - **CodAmountUpdated** — the same, for an amount collected on delivery.
 *   - **BalanceDue** — paid already and now more: a separate payment for the
 *     difference, which dispatch waits for.
 *   - **RefundDue** — paid already and now less: a refund request for the
 *     difference, refunded only once it is processed.
 *
 * A paid wholesale order settles its difference in the same save (D71):
 *
 *   - **WalletCharged** — now more: the difference was taken from the business's wallet.
 *   - **WalletRefunded** — now less: the difference went back to the business's wallet.
 *   - **PaidOnline** — now more: the business paid the difference, or part of it, online.
 */
enum RevisionPaymentConsequence: string
{
    use HasTranslatedLabel;

    case None = 'none';
    case PaymentAmountUpdated = 'payment_amount_updated';
    case CodAmountUpdated = 'cod_amount_updated';
    case BalanceDue = 'balance_due';
    case RefundDue = 'refund_due';
    case WalletCharged = 'wallet_charged';
    case WalletRefunded = 'wallet_refunded';
    case PaidOnline = 'paid_online';

    protected static function statusLabelGroup(): string
    {
        return 'revision_payment';
    }

    /** Whether someone still has to act before the money matches the order. */
    public function needsFollowUp(): bool
    {
        return in_array($this, [self::BalanceDue, self::RefundDue], true);
    }
}
