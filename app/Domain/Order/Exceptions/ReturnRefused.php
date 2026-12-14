<?php

namespace App\Domain\Order\Exceptions;

use RuntimeException;

/**
 * A return the ERP will not take, or a step on one it will not take now
 * (§18.2, contract §6.3, P6-12).
 *
 * Carries the HTTP status and a stable code, in the same shape as an order
 * refusal, so one answer serves the storefront, the partner's screen and the
 * staff screen. Details never name another partner's data, a warehouse, a cost
 * or an internal identifier (D12).
 */
class ReturnRefused extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    /**
     * The order has not been delivered, so there is nothing to send back yet.
     */
    /** The new delivery for an exchange cannot be priced: its zone has no delivery charge set (D46). */
    public static function exchangeDeliveryNotConfigured(): self
    {
        return new self(422, 'exchange_delivery_not_configured', "The delivery charge for this order's area has not been set up, so the exchange cannot be priced yet.");
    }

    /**
     * An exchange is approved, and its goods counted in, whole: its replacement is a
     * frozen order of exactly what was asked for, and cannot be shipped in part.
     */
    public static function exchangeMustBeWhole(): self
    {
        return new self(422, 'exchange_must_be_whole', 'An exchange is approved for every item asked for, or refused. Refuse it and ask again for fewer.');
    }

    public static function notDelivered(): self
    {
        return new self(409, 'order_not_returnable', 'This order cannot be returned in its current state.');
    }

    public static function windowClosed(?string $closedAt = null): self
    {
        return new self(409, 'return_window_closed', 'The time to send this order back has passed.', array_filter([
            'window_closed_at' => $closedAt,
        ]));
    }

    public static function nothingReturnable(): self
    {
        return new self(422, 'nothing_returnable', 'Everything on this order has already been sent back.');
    }

    public static function lineNotReturnable(string $sku, int $requested, int $returnable): self
    {
        return new self(422, 'quantity_not_returnable', sprintf('Only %d of BPC %s can be sent back.', $returnable, $sku), [
            'sku' => $sku,
            'requested' => $requested,
            'returnable' => $returnable,
        ]);
    }

    public static function lineNotOnOrder(string $sku): self
    {
        return new self(422, 'line_not_on_order', 'That line is not part of this order.', ['sku' => $sku]);
    }

    public static function noLines(): self
    {
        return new self(422, 'no_lines', 'A return names at least one line and one unit.');
    }

    /**
     * The move being asked for is not one this return can make now.
     */
    public static function notInThatState(): self
    {
        return new self(409, 'return_not_in_that_state', 'This return is not at a stage where that can be done.');
    }

    public static function decisionNeedsAReason(): self
    {
        return new self(422, 'decision_needs_a_reason', 'A decision on a return is recorded with the reason for it.');
    }

    public static function moreThanApproved(string $sku, int $received, int $approved): self
    {
        return new self(422, 'more_than_approved', sprintf('Only %d of BPC %s was approved to come back.', $approved, $sku), [
            'sku' => $sku,
            'received' => $received,
            'approved' => $approved,
        ]);
    }

    /** The parcel coming back from the courier was already received, or is no longer expected. */
    public static function courierReturnClosed(): self
    {
        return new self(409, 'courier_return_closed', 'This parcel is no longer waiting to be received.');
    }

    /** More units counted in for a line than went out with the parcel. */
    public static function courierReturnOverCounted(string $sku): self
    {
        return new self(422, 'courier_return_over_counted', sprintf(
            'More units of BPC %s were counted than went out with the parcel.',
            $sku,
        ), ['sku' => $sku]);
    }

    /** Damaged units were counted: say who is responsible for them, Partner or Banij. */
    public static function courierReturnDamageResponsibilityRequired(): self
    {
        return new self(422, 'courier_return_damage_responsibility_required', 'Some units are damaged. Choose who is responsible for them: the Partner or Banij.');
    }

    /** Some units did not come back: say what happened to them. */
    public static function courierReturnNoteRequired(): self
    {
        return new self(422, 'courier_return_note_required', 'Some units did not come back. Add a note saying what happened to them.');
    }

    /** The units of a line cannot be found where the order took them from. */
    public static function courierReturnStockMissing(string $sku): self
    {
        return new self(409, 'courier_return_stock_missing', sprintf(
            'The units of BPC %s are not recorded as sent out, so they cannot be taken back into stock.',
            $sku,
        ), ['sku' => $sku]);
    }

    /**
     * The units were never recorded as sold, so there is nothing to bring back.
     *
     * Delivery is what moves units into sold stock (§19.1, §20). Until
     * fulfilment records it, a return has nothing to restore and this says so
     * rather than inventing a source for the units.
     */
    public static function nothingSoldToRestore(string $sku): self
    {
        return new self(409, 'stock_not_recorded_as_sold', sprintf(
            'BPC %s was never recorded as sold, so it cannot be brought back into stock.',
            $sku,
        ), ['sku' => $sku]);
    }

    public static function refundAlreadyOpen(): self
    {
        return new self(409, 'refund_already_open', 'A refund for this order\'s goods is already waiting for a decision. Decide that one first.');
    }

    public static function notAwaitingManualRefund(): self
    {
        return new self(409, 'refund_not_manual', 'This refund is not one a person settles by hand.');
    }

    public static function busy(): self
    {
        return new self(409, 'return_busy', 'This return is being processed by another request. Retry shortly.');
    }

    /**
     * A Partner's request is attributed to the Partner until staff, who have seen
     * the evidence and the goods, decide otherwise. It is never theirs to waive.
     */
    public static function partnerCannotDeclareBanijResponsible(): self
    {
        return new self(403, 'responsibility_is_staffs_to_decide', 'Only Banij staff can decide that Banij is responsible.');
    }

    public static function responsibilityNeedsAReason(): self
    {
        return new self(422, 'responsibility_needs_a_reason', 'Changing who is responsible is recorded with the reason for it.');
    }

    /** An exchange is for goods that arrived: only a delivered order can be exchanged. */
    public static function exchangeNeedsDeliveredOrder(): self
    {
        return new self(409, 'exchange_needs_a_delivered_order', 'Only a delivered order can be exchanged.');
    }

    public static function replacementUnavailable(string $sku): self
    {
        return new self(422, 'replacement_unavailable', sprintf('BPC %s cannot be sent as a replacement: it is not one this shop sells.', $sku), ['sku' => $sku]);
    }

    public static function replacementOutOfStock(string $sku): self
    {
        return new self(409, 'replacement_out_of_stock', sprintf('There is not enough stock of BPC %s to send the replacement.', $sku), ['sku' => $sku]);
    }

    public static function nothingToCollect(): self
    {
        return new self(409, 'nothing_to_collect', 'This exchange has no extra amount waiting to be collected.');
    }

    public static function deliveryBearerLocked(): self
    {
        return new self(409, 'exchange_delivery_bearer_locked', (string) __('cases.errors.exchange_delivery_bearer_locked'));
    }

    public static function exchangeNotPayableOnline(): self
    {
        return new self(409, 'exchange_not_payable_online', (string) __('cases.errors.exchange_not_payable_online'));
    }

    /**
     * The customer's payment for the exchange is with the gateway, waiting for
     * its answer: nothing that changes what they owe, or opens another payment,
     * may happen until it comes (D35, amended 2027-01-16).
     */
    public static function exchangePaymentInFlight(): self
    {
        return new self(409, 'exchange_payment_in_flight', (string) __('cases.errors.exchange_payment_in_flight'));
    }

    /** Money already arrived for the exchange online: no second payment is opened for it. */
    public static function exchangeAlreadyPaid(): self
    {
        return new self(409, 'exchange_already_paid', (string) __('cases.errors.exchange_already_paid'));
    }

    /** No Banij gateway can take the payment just now. */
    public static function exchangeGatewayUnavailable(): self
    {
        return new self(422, 'exchange_gateway_unavailable', (string) __('cases.errors.exchange_gateway_unavailable'));
    }

    public static function wrongWorkflow(): self
    {
        return new self(409, 'return_uses_the_earlier_flow', 'This return was placed before the case workflow and is finished the way it started.');
    }

    public static function parcelNotReceived(): self
    {
        return new self(409, 'parcel_not_received', 'The parcel has not been marked as received yet.');
    }

    public static function inspectionNotFinished(): self
    {
        return new self(409, 'inspection_not_finished', 'Inspection has to be completed and approved before this can be done.');
    }

    public static function inspectionNeedsEveryLine(): self
    {
        return new self(422, 'inspection_needs_every_line', 'Every line of the case is counted and given a disposition at inspection.');
    }

    public static function needsAWarehouse(): self
    {
        return new self(422, 'inspection_needs_a_warehouse', 'Choose the warehouse the goods were received into.');
    }

    public static function refundExceedsPayment(): self
    {
        return new self(422, 'refund_exceeds_payment', 'The refund would be more than the customer paid.');
    }
}
