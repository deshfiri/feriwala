<?php

namespace App\Domain\Order\Data;

use App\Support\Money\Money;

/**
 * Where a wholesale order's money stands, and what a new total would mean for
 * it (D70). Worked out from the order's payments and their refunds, never from
 * a figure kept on the order.
 */
final readonly class WholesaleOrderMoney
{
    /**
     * @param  Money  $total  what the order comes to now
     * @param  Money  $paid  everything paid for it: the first payment and every later change's
     * @param  Money  $refunded  everything given back, or promised back
     */
    public function __construct(
        public Money $total,
        public Money $paid,
        public Money $refunded,
    ) {}

    /** What Banij holds for this order. */
    public function held(): Money
    {
        return $this->paid->minus($this->refunded);
    }

    /** What is still owed on it as it stands; nothing on an order paid in full. */
    public function outstanding(): Money
    {
        return $this->over($this->total, $this->held());
    }

    /** What has to be paid for the order to come to `$total`. */
    public function dueFor(Money $total): Money
    {
        return $this->over($total, $this->held());
    }

    /** What goes back if the order comes to `$total`: never more than is held. */
    public function refundFor(Money $total): Money
    {
        return $this->over($this->held(), $total);
    }

    private function over(Money $amount, Money $against): Money
    {
        return $amount->greaterThan($against) ? $amount->minus($against) : Money::zero($amount->currency);
    }
}
