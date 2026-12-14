<?php

namespace App\Domain\Order\Data;

use App\Domain\Order\Enums\ExchangeDeliveryBearer;
use App\Support\Money\Money;

/**
 * Who pays what on an exchange, once its delivery has a bearer (D35, amended
 * 2027-01-16). The one place this is worked out, for the estimate and for the
 * case alike, so the two can never differ.
 *
 *   - The customer pays the dearer replacement's difference.
 *   - A delivery that is the customer's is taken off what they are owed back
 *     first, and only the rest is added to what they pay: a ৳200 refund with
 *     a ৳120 delivery becomes an ৳80 refund, and nothing to pay.
 *   - A delivery that is the Partner's or Banij's is not the customer's at all;
 *     it is charged to that party when the case settles.
 */
final readonly class ExchangeSplit
{
    public function __construct(
        /** What the customer pays: collected on delivery, or online. */
        public Money $customerDue,
        /** What the customer is owed back, after their delivery is taken off. */
        public Money $refundDue,
        /** The delivery charged to the Partner or Banij; zero when the customer pays it. */
        public Money $chargedDelivery,
    ) {}

    /**
     * What the customer was owed back before their delivery was taken off it:
     * the price difference itself, whoever pays the delivery.
     */
    public static function priceRefund(Money $additionalDue, Money $refundDue, Money $delivery, Money $customerDue, ?ExchangeDeliveryBearer $bearer): Money
    {
        return $bearer === ExchangeDeliveryBearer::Customer
            ? $refundDue->plus($additionalDue->plus($delivery)->minus($customerDue))
            : $refundDue;
    }

    public static function of(ExchangeQuote $quote, ?ExchangeDeliveryBearer $bearer): self
    {
        return self::from($quote->additionalDue, $quote->refundDue, $quote->delivery, $bearer);
    }

    /**
     * @param  Money  $additionalDue  the dearer replacement's difference
     * @param  Money  $refundDue  the cheaper replacement's difference, before any delivery is taken off
     */
    public static function from(Money $additionalDue, Money $refundDue, Money $delivery, ?ExchangeDeliveryBearer $bearer): self
    {
        if ($bearer !== ExchangeDeliveryBearer::Customer) {
            return new self($additionalDue, $refundDue, $delivery);
        }

        $offset = $refundDue->lessThan($delivery) ? $refundDue : $delivery;

        return new self(
            customerDue: $additionalDue->plus($delivery->minus($offset)),
            refundDue: $refundDue->minus($offset),
            chargedDelivery: $delivery->minus($delivery),
        );
    }
}
