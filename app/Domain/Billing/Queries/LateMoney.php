<?php

namespace App\Domain\Billing\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;

/**
 * What becomes of money that arrived after its checkout had closed (D146): who has to do
 * what about it while it waits, and where it went after that.
 *
 * One answer for the payment's own page and for the list of them
 * (`php artisan payments:late`). Each is a line of `payments.reconciliation`.
 */
class LateMoney
{
    /**
     * @return string|null the line that says so; null for a payment that was never late, and
     *                     for one that went on to count for what it was for
     */
    public function line(Payment $payment): ?string
    {
        if ($payment->reconciliation_required_at === null) {
            return null;
        }

        return $payment->needsReconciliation() ? 'help.'.$this->toDo($payment) : $this->wentTo($payment);
    }

    /** Who has to do what, while it still waits. */
    protected function toDo(Payment $payment): string
    {
        if ($payment->isPartnerOwned()) {
            return 'partner';
        }

        $order = $this->order($payment);

        return match (true) {
            // Neither over nor waiting: what staff decide about the hold decides this too.
            $order?->status === OrderStatus::OnHold => 'held',
            $payment->late_money_waiting_at !== null => 'waiting',
            $order !== null => 'order',
            $payment->purpose === PaymentPurpose::WholesaleAdjustment => 'change',
            $payment->purpose->creditsWallet() => 'wallet',
            $payment->purpose === PaymentPurpose::ExchangeDifference => 'exchange',
            in_array($payment->purpose, [
                PaymentPurpose::Activation,
                PaymentPurpose::PackageRenewal,
                PaymentPurpose::PackageUpgrade,
                PaymentPurpose::PackageDowngrade,
            ], true) => 'package',
            default => 'other',
        };
    }

    /** Where it went, once nobody has to do anything about it. */
    protected function wentTo(Payment $payment): ?string
    {
        $refunded = $payment->status === PaymentStatus::Refunded;

        return match (true) {
            $payment->purpose === PaymentPurpose::WebsiteOrder => match (true) {
                $refunded => 'refunded',
                $this->order($payment)?->status === OrderStatus::RefundPending => 'refund_open',
                default => null,
            },
            $payment->purpose->creditsWallet() => $payment->wallet_credited_at === null ? null : 'in_wallet',
            // A business's own order or change is always refunded to its wallet (D34).
            $payment->purpose->paysForOrder(), $payment->purpose === PaymentPurpose::WholesaleAdjustment => $refunded ? 'in_wallet' : null,
            default => null,
        };
    }

    protected function order(Payment $payment): ?Order
    {
        return $payment->purpose->paysForOrder()
            ? Order::query()->where('payment_id', $payment->id)->first()
            : null;
    }
}
