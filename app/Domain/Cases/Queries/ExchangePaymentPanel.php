<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Billing\Enums\PaymentStatus;
use App\Domain\Order\Actions\SendOrderPaymentLink;
use App\Domain\Order\Enums\ExchangePaymentMethod;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\ExchangePayments;
use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Support\Money\Money;

/**
 * The exchange's online payment as the case page shows it (D35, amended
 * 2027-01-16), in the shape the order payment card already reads: what the
 * customer pays, whether it is paid, when the link closes, and whether a link
 * can be sent. Null for an exchange paid by cash on delivery or owing nothing,
 * unless money arrived for it online all the same.
 *
 * A link is offered only while one can be paid: the exchange still going
 * ahead, still owed, nothing received yet, and no payment with the gateway
 * waiting for its answer. What needs a person is said in `notice`: money to
 * give back (the exchange was called off, or more arrived than is owed), less
 * arriving than is owed, or a payment being confirmed.
 */
class ExchangePaymentPanel
{
    public function __construct(
        protected SendOrderPaymentLink $links,
        protected ExchangePayments $payments,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function for(OrderReturn $case, bool $mayShare, string $linkUrl): ?array
    {
        if (! $case->isExchange()) {
            return null;
        }

        $received = $this->payments->received($case);
        $due = $case->exchange_customer_due ?? Money::zero($received->currency);

        if (($case->exchange_payment_method !== ExchangePaymentMethod::Online || ! $due->isPositive())
            && ! $this->payments->hasReceived($case)) {
            return null;
        }

        $order = $case->exchange_order_id === null ? null : Order::query()->find($case->exchange_order_id);
        $payment = $order?->gatewayPayment();
        $calledOff = $case->isCalledOff() || $order?->status === OrderStatus::Cancelled;
        $collected = $case->exchange_difference_state === 'collected';
        $inFlight = $payment?->status === PaymentStatus::Pending;
        $giveBack = $this->toGiveBack($case, $received, $due, $calledOff, $collected);

        $awaiting = $case->exchange_difference_state === 'collection_pending'
            && ! $calledOff
            && ! $inFlight
            && $received->isZero()
            && $order?->awaitsPayment() === true;

        return [
            'method' => 'online',
            'status' => match (true) {
                $collected => $case->exchange_collected_by === 'shop' ? 'collected' : PaymentStatus::Paid->value,
                $received->isPositive() => PaymentStatus::Paid->value,
                default => $payment->status->value ?? 'draft',
            },
            'amount' => $due->jsonSerialize(),
            // Only a link that can still be paid has time left.
            'expires_at' => $payment !== null && in_array($payment->status, ExchangePayments::PAYABLE, true)
                ? $payment->expires_at?->toIso8601String()
                : null,
            'awaiting' => $awaiting,
            'can_share' => $awaiting && $mayShare,
            'has_email' => is_string($order?->customer['email'] ?? null),
            'sends_left' => $order === null ? SendOrderPaymentLink::MAX_SENDS : max(0, SendOrderPaymentLink::MAX_SENDS - $this->links->sendsUsed($order)),
            // An exchange's link is only ever sent by hand: the first send is not "again".
            'sent' => $order !== null && $this->links->sendsUsed($order) > 0,
            'link_url' => $linkUrl,
            'give_back' => $giveBack->isPositive(),
            'notice' => match (true) {
                $giveBack->isPositive() && $calledOff => ['kind' => 'give_back', 'amount' => $giveBack->jsonSerialize(), 'due' => null],
                $giveBack->isPositive() => ['kind' => 'give_back_extra', 'amount' => $giveBack->jsonSerialize(), 'due' => null],
                ! $collected && ! $calledOff && $received->isPositive() && $received->lessThan($due) => ['kind' => 'short', 'amount' => $received->jsonSerialize(), 'due' => $due->jsonSerialize()],
                $inFlight && ! $collected && ! $calledOff => ['kind' => 'in_flight', 'amount' => null, 'due' => null],
                default => null,
            },
        ];
    }

    /**
     * What the customer paid online that is not owed: all of it when the
     * exchange was called off or collected another way; what is past the amount
     * owed when Banij's gateway collected it.
     */
    protected function toGiveBack(OrderReturn $case, Money $received, Money $due, bool $calledOff, bool $collected): Money
    {
        $zero = Money::zero($received->currency);

        if ($calledOff) {
            return $received;
        }

        if (! $collected) {
            return $zero;
        }

        if (in_array($case->exchange_collected_by, ['shop', 'courier'], true)) {
            return $received;
        }

        $excess = $received->minus($due);

        return $excess->isPositive() ? $excess : $zero;
    }
}
