<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Data\WholesaleOrderMoney;
use App\Domain\Order\Enums\WholesaleChangeStatus;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\WholesaleChangeRequest;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every payment a wholesale order has had: the one it was placed with and its
 * part paid from the wallet (D138), and one for each later change that added to
 * it (D71).
 *
 * Money that arrived for a change not made yet, or never to be made, is not the
 * order's: it is counted only once the change is, or goes to the wallet.
 */
class WholesaleOrderPayments
{
    public function __construct(
        protected RefundableAmount $refundable,
    ) {}

    /**
     * Payments whose money arrived, newest first — the order refunds come out
     * of them, so a change is undone before what came before it.
     *
     * @param  Payment|null  $making  the payment of the change being made right now
     * @return Collection<int, Payment>
     */
    public function settled(Order $order, bool $lock = false, ?Payment $making = null): Collection
    {
        return Payment::query()
            ->where(fn (Builder $query) => $query
                ->whereKey($order->payment_id)
                // What the wallet paid of the order, beside the online payment (D138).
                ->orWhere(fn (Builder $part) => $part->whereNotNull('wallet_part_of_payment_id')->where('wallet_part_of_payment_id', $order->payment_id))
                ->orWhere(fn (Builder $change) => $change
                    ->where('purpose', PaymentPurpose::WholesaleAdjustment->value)
                    ->where('payable_type', $order->getMorphClass())
                    ->where('payable_id', $order->id)
                    ->where(fn (Builder $made) => $made
                        ->whereKey($making?->id)
                        ->orWhereNotIn('id', WholesaleChangeRequest::query()
                            ->where('order_id', $order->id)
                            ->where('status', '<>', WholesaleChangeStatus::Applied->value)
                            ->whereNotNull('payment_id')
                            ->select('payment_id')))))
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
            ->orderByDesc('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get()
            ->toBase();
    }

    public function money(Order $order, bool $lock = false, ?Payment $making = null): WholesaleOrderMoney
    {
        $zero = Money::zero($order->total->currency);
        $paid = $zero;
        $refunded = $zero;

        foreach ($this->settled($order, $lock, $making) as $payment) {
            $paid = $paid->plus($payment->amount);
            $refunded = $refunded->plus($this->refundable->claimed($payment));
        }

        return new WholesaleOrderMoney($order->total, $paid, $refunded);
    }
}
