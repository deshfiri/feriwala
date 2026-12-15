<?php

namespace App\Domain\Order\Queries;

use App\Domain\Billing\Enums\PaymentPurpose;
use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Billing\Models\Payment;
use App\Domain\Billing\Queries\RefundableAmount;
use App\Domain\Order\Data\WholesaleOrderMoney;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Every payment a wholesale order has had: the one it was placed with, and one
 * for each later change that added to it (D70).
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
     * @return Collection<int, Payment>
     */
    public function settled(Order $order, bool $lock = false): Collection
    {
        return Payment::query()
            ->where(fn (Builder $query) => $query
                ->whereKey($order->payment_id)
                ->orWhere(fn (Builder $change) => $change
                    ->where('purpose', PaymentPurpose::WholesaleAdjustment->value)
                    ->where('payable_type', $order->getMorphClass())
                    ->where('payable_id', $order->id)))
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
            ->orderByDesc('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate())
            ->get()
            ->toBase();
    }

    public function money(Order $order, bool $lock = false): WholesaleOrderMoney
    {
        $zero = Money::zero($order->total->currency);
        $paid = $zero;
        $refunded = $zero;

        foreach ($this->settled($order, $lock) as $payment) {
            $paid = $paid->plus($payment->amount);
            $refunded = $refunded->plus($this->refundable->claimed($payment));
        }

        return new WholesaleOrderMoney($order->total, $paid, $refunded);
    }
}
