<?php

namespace App\Domain\Order\Exceptions;

use App\Domain\Account\AccountTypeRules;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
use App\Domain\Order\Models\Order;
use App\Support\Money\Money;
use RuntimeException;

/**
 * A storefront's order the ERP will not take, in the contract's terms
 * (contract §4.5, §6.1, P5-23).
 *
 * Each refusal carries the HTTP status and stable `code` the contract names, a
 * message for a person, and details a storefront can act on. Details never hold
 * another partner's data, an internal identifier, a cost or a wholesale price —
 * only selling-side figures and what the storefront itself sent (D12).
 */
class WebsiteOrderRefused extends RuntimeException
{
    public const INSUFFICIENT_PARTNER_BALANCE = 'insufficient_partner_balance';

    public const DISCOUNT_ABOVE_MARGIN = 'discount_above_margin';

    public const PRICE_BELOW_WHOLESALE = 'price_below_wholesale';

    /**
     * @param  array<string, mixed>  $details  sent to the storefront with the error
     * @param  array<string, mixed>  $internal  for the partner and staff only; never sent to a storefront
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly array $details = [],
        public readonly array $internal = [],
    ) {
        parent::__construct($message);
    }

    public static function notAcceptingOrders(): self
    {
        return new self(409, 'website_not_accepting_orders', 'This website is not taking orders in its current state.');
    }

    /**
     * A customer order that cannot be given a delivery charge (D37), said in
     * terms a customer can act on:
     *
     *   - no district can be resolved from the address: `422
     *     delivery_address_required`, pointing at the address field;
     *   - no rate is configured: the code every storefront already handles,
     *     `409 website_not_accepting_orders`, with "Delivery charge is not
     *     configured" and the reason for staff in the details.
     */
    public static function fromDeliveryCharge(DeliveryChargeRefused $refused, string $field = 'delivery_address'): self
    {
        if ($refused->reason === DeliveryChargeRefused::NOT_CONFIGURED) {
            return new self(409, 'website_not_accepting_orders', 'Delivery charge is not configured. Please try again later.', [
                'reason' => DeliveryChargeRefused::NOT_CONFIGURED,
            ]);
        }

        return new self(422, DeliveryChargeRefused::ADDRESS_UNRESOLVED, $refused->getMessage(), [
            'field' => $field,
        ]);
    }

    /**
     * A Conditional account's wallet cannot cover the order's wholesale product
     * price and delivery charge ({@see AccountTypeRules}).
     *
     * Said to a shopper the way every storefront already handles a shop that
     * cannot take orders, in neutral words: never the partner's balance. The
     * partner, and staff, read the reason and the amounts in the details.
     */
    public static function insufficientPartnerBalance(Money $required, Money $available): self
    {
        return new self(409, 'website_not_accepting_orders', 'This shop cannot take this order right now. Please try again later.', internal: [
            'reason' => self::INSUFFICIENT_PARTNER_BALANCE,
            'required' => $required->jsonSerialize(),
            'available' => $available->jsonSerialize(),
        ]);
    }

    public function isInsufficientPartnerBalance(): bool
    {
        return ($this->internal['reason'] ?? null) === self::INSUFFICIENT_PARTNER_BALANCE;
    }

    public static function productUnavailable(string $sku): self
    {
        return new self(422, 'product_unavailable', 'That product is not on sale on this website.', ['sku' => $sku]);
    }

    public static function quantityNotAllowed(string $sku, int $quantity, int $minimum, ?int $maximum): self
    {
        return new self(422, 'quantity_not_allowed', 'That quantity cannot be ordered for this product.', [
            'sku' => $sku,
            'requested' => $quantity,
            'minimum' => $minimum,
            'maximum' => $maximum,
        ]);
    }

    public static function insufficientStock(string $sku, int $requested, int $available): self
    {
        return new self(422, 'insufficient_stock', sprintf('Only %d units of BPC %s remain.', $available, $sku), [
            'sku' => $sku,
            'requested' => $requested,
            'available' => $available,
        ]);
    }

    /**
     * @param  array<string, mixed>  $authoritative
     */
    public static function priceMismatch(array $authoritative, ?Money $submittedGrandTotal): self
    {
        return new self(422, 'price_mismatch', 'Prices have changed since this cart was built. Ask the customer to review the updated total.', [
            'authoritative' => $authoritative,
            'submitted_grand_total' => $submittedGrandTotal?->jsonSerialize(),
        ]);
    }

    public static function discountTooLarge(): self
    {
        return new self(422, 'discount_too_large', 'The discount must be less than the price of the goods.');
    }

    /**
     * A discount the Partner typed that is more than their profit on the order
     * (D144). How much they could give is for them alone: it says what the goods
     * cost them, so it never travels in the details.
     */
    public static function discountAboveMargin(Money $limit): self
    {
        return new self(422, 'discount_too_large', 'The discount is more than the profit on this order.', internal: [
            'reason' => self::DISCOUNT_ABOVE_MARGIN,
            'limit' => $limit->jsonSerialize(),
            'limit_text' => $limit->isPositive() ? $limit->format() : null,
        ]);
    }

    /**
     * A manual order's line Banij supplies, priced under its wholesale price
     * before any discount (D144). Told to the Partner who set that price.
     */
    public static function priceBelowWholesale(string $sku, string $name): self
    {
        return new self(422, self::PRICE_BELOW_WHOLESALE, 'That product is priced below its wholesale price.', ['sku' => $sku], [
            'reason' => self::PRICE_BELOW_WHOLESALE,
            'product' => $name,
        ]);
    }

    public static function priceOutsideRules(string $sku): self
    {
        return new self(422, 'price_outside_rules', 'That product is not on sale at its current price on this website.', ['sku' => $sku]);
    }

    public static function paymentUnverified(): self
    {
        return new self(422, 'payment_unverified', 'A payment cannot be claimed by the storefront. Banij opens the payment and confirms it with the gateway.');
    }

    public static function paymentMethodUnavailable(string $method): self
    {
        return new self(422, 'payment_method_unavailable', 'That payment method is not available for this website.', ['method' => $method]);
    }

    /**
     * The chosen gateway (EPS) will not open a payment without the payer's full
     * postal address, and the order's own address does not give one. Refused
     * before anything is held, rather than failing when the customer opens the
     * payment page; the customer's address is never made up or borrowed.
     *
     * @param  list<string>  $missing
     */
    public static function payerAddressIncomplete(array $missing): self
    {
        return new self(422, 'payer_address_incomplete', 'Online payment needs your full address, including the postcode. Add what is missing, or choose cash on delivery.', [
            'field' => 'shipping_address',
            'missing' => $missing,
        ]);
    }

    public static function codNotAvailable(): self
    {
        return new self(422, 'payment_method_unavailable', 'This website cannot take cash on delivery.', ['method' => 'cod']);
    }

    public static function codLimitExceeded(Money $maximum): self
    {
        return new self(422, 'cod_limit_exceeded', 'This order is above what may be taken on delivery.', [
            'maximum' => $maximum->jsonSerialize(),
        ]);
    }

    public static function notAwaitingConfirmation(): self
    {
        return new self(409, 'order_not_awaiting_confirmation', 'This order is not waiting to be confirmed.');
    }

    /**
     * The code was wrong, has run out of guesses, or was never issued.
     *
     * One answer for all three: which of them it was tells somebody guessing
     * whether the order exists and how close they are (§6.2).
     */
    public static function confirmationRefused(): self
    {
        return new self(422, 'confirmation_refused', 'That code is not right, or it has expired. Ask for a new one.');
    }

    public static function confirmationExpired(): self
    {
        return new self(409, 'confirmation_expired', 'The time to confirm this order has passed.');
    }

    public static function confirmationTooSoon(int $seconds): self
    {
        return new self(429, 'confirmation_code_too_soon', 'A code was sent a moment ago. Wait before asking for another.', [
            'retry_after' => $seconds,
        ]);
    }

    /**
     * Every code this order may be sent has been sent (§6.2). The window
     * still runs; staff can see why no more are coming.
     */
    public static function confirmationCodesExhausted(): self
    {
        return new self(429, 'confirmation_code_limit_reached', 'No more codes can be sent for this order.');
    }

    /**
     * The coupon cannot be used on this order (D44). `reason` is one of:
     * unknown, inactive, not_started, expired, used_up, customer_limit,
     * minimum_order (with the `minimum`), no_matching_items, too_large,
     * customer_restricted (staff stopped coupons for this number, D137).
     *
     * @param  array<string, mixed>  $details
     */
    public static function couponRefused(string $code, string $reason, array $details = []): self
    {
        return new self(422, 'coupon_not_applicable', 'That coupon cannot be used on this order.', [
            'coupon_code' => mb_substr($code, 0, 64),
            'reason' => $reason,
            ...$details,
        ]);
    }

    public static function invalidMobileNumber(): self
    {
        return new self(422, 'invalid_mobile_number', 'The customer\'s mobile number could not be resolved.');
    }

    public static function returnUrlNotAllowed(): self
    {
        return new self(422, 'return_url_not_allowed', 'The return address must be an https address on this website.');
    }

    public static function duplicate(Order $order): self
    {
        return new self(409, 'duplicate_storefront_order', 'An order with this storefront reference already exists.', [
            'order' => ['id' => $order->public_id, 'reference' => $order->reference],
        ]);
    }

    /**
     * Fraud protection (D47). The answer is the same whoever is blocked and
     * whatever blocked them, and never names an order the customer already has.
     */
    public static function customerBlocked(): self
    {
        return new self(422, 'order_not_accepted', 'This order cannot be taken online. Please contact the shop.');
    }

    /**
     * Staff stopped new orders for this customer's number, Banij-wide (D137).
     * The shopper reads the same neutral words a blocked number does; the shop
     * taking an order by hand, and staff, read the reason in the details.
     */
    public static function customerRestricted(): self
    {
        return new self(422, 'order_not_accepted', 'This order cannot be taken online. Please contact the shop.', internal: [
            'reason' => 'customer_restricted',
        ]);
    }

    /**
     * Staff stopped cash on delivery for this customer's number (D137). The
     * code every storefront already handles: it sends the customer back to
     * choose another way to pay.
     */
    public static function codRestricted(): self
    {
        return new self(422, 'payment_method_unavailable', 'Cash on delivery is not available for this order. Please pay online.', [
            'method' => 'cod',
        ], [
            'reason' => 'customer_restricted',
        ]);
    }

    /** The same customer ordered the same things here moments ago. */
    public static function repeatedOrder(): self
    {
        return new self(409, 'repeated_order', 'This customer placed the same order a few minutes ago.');
    }

    /** Not 429: a storefront retries a 429 by itself, and this answer will not change. */
    public static function tooManyOrders(): self
    {
        return new self(422, 'too_many_orders', 'Too many orders in a short time. Please try again later or contact the shop.');
    }

    public static function keyReused(): self
    {
        return new self(409, 'idempotency_key_reused', 'This idempotency key was already used for a different order.');
    }

    public static function busy(): self
    {
        return new self(409, 'request_in_progress', 'This order is being processed by another request. Retry shortly.');
    }
}
