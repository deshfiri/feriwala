<?php

namespace App\Domain\Wholesale\Data;

use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\PlatformFee\Data\PlatformFeeCharge;
use App\Domain\Tax\Data\TaxBreakdown;
use App\Domain\Tax\Data\TaxCharge;
use App\Support\Money\Money;

/**
 * A wholesale checkout as the server prices it now (§14, P4-6, P4-7).
 *
 * The cart's own quote, the coupon somebody entered as it stands today — accepted
 * with what it takes off, or refused with why — the delivery charge, the tax on
 * goods and delivery, the Platform fee on the goods, and the total that follows,
 * with the addresses the order would go to. Every figure is worked out again on each
 * request; nothing here was sent by the browser.
 */
readonly class CheckoutQuote
{
    /**
     * @param  array<int, CheckoutLineCharge>  $lineCharges  each purchasable line's discount share and tax, in cart order
     * @param  Money  $discount  what the coupon takes off the goods
     */
    public function __construct(
        public CartQuote $cart,
        public ?CouponOutcome $coupon,
        public Money $discount,
        public Money $delivery,
        public TaxBreakdown $tax,
        /** On the goods after their discount, and part of the total (D140). */
        public PlatformFeeCharge $platformFee,
        public Money $total,
        public ?UserAddress $billingAddress = null,
        public ?UserAddress $shippingAddress = null,
        public array $lineCharges = [],
        public ?TaxCharge $deliveryTax = null,
        public ?WholesaleDestination $destination = null,
        /** What a delivery coupon took off delivery; `delivery` is after it (D124). */
        public ?Money $deliveryDiscount = null,
    ) {}

    /** All the coupon takes off: the goods' discount and the delivery discount. */
    public function couponDiscount(): Money
    {
        return $this->deliveryDiscount === null ? $this->discount : $this->discount->plus($this->deliveryDiscount);
    }

    /**
     * A digest of everything this checkout would charge and where it would go
     * (P4-8).
     *
     * Two quotes with the same fingerprint bill the same units at the same prices,
     * with the same discount, delivery charge, tax and Platform fee, to the same
     * addresses. A confirmation is held against it, so any later change — to the
     * cart, a price, a charge, a coupon or an address — shows as a confirmation that
     * no longer stands. The Platform fee is told by the total: it is the only part of
     * it not listed here by itself.
     */
    public function fingerprint(): string
    {
        $lines = [];

        foreach ($this->cart->lines as $line) {
            $lines[] = [
                'line' => $line->item->public_id,
                'product' => $line->item->product_id,
                'variant' => $line->item->product_variant_id,
                'quantity' => $line->item->quantity,
                'unit_price' => $line->unitPrice?->toDecimal(),
                'line_total' => $line->lineTotal?->toDecimal(),
                'problems' => $line->problems,
            ];
        }

        return hash('sha256', json_encode([
            'currency' => $this->total->currency->value,
            'lines' => $lines,
            'subtotal' => $this->cart->subtotal->toDecimal(),
            'coupon' => $this->coupon !== null && $this->coupon->isAccepted ? $this->coupon->coupon?->code : null,
            'discount' => $this->discount->toDecimal(),
            'delivery' => $this->delivery->toDecimal(),
            'delivery_discount' => $this->deliveryDiscount?->toDecimal(),
            'tax' => array_map(fn (TaxCharge $charge) => [
                $charge->code,
                $charge->rateBasisPoints,
                $charge->mode->value,
                $charge->net->toDecimal(),
                $charge->tax->toDecimal(),
            ], $this->tax->charges),
            'total' => $this->total->toDecimal(),
            'billing' => $this->billingAddress?->toSnapshot(),
            'destination' => $this->destination?->value,
            // Kept at Banij Warehouse, nothing is sent anywhere.
            'shipping' => $this->destination === WholesaleDestination::Warehouse ? null : $this->shippingAddress?->toSnapshot(),
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * The order has somewhere to be billed, and, when it is delivered, somewhere
     * to go. Kept at Banij Warehouse it needs no shipping address.
     */
    public function hasAddresses(): bool
    {
        return $this->billingAddress !== null
            && ($this->destination === WholesaleDestination::Warehouse || $this->shippingAddress !== null);
    }

    /**
     * Whether this checkout can go on to confirmation: the cart passes its own
     * checks and the order has somewhere to be billed and delivered.
     */
    public function isReadyToConfirm(): bool
    {
        return $this->cart->isReadyForCheckout() && $this->destination !== null && $this->hasAddresses();
    }
}
