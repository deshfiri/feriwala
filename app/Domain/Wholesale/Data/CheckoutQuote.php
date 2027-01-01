<?php

namespace App\Domain\Wholesale\Data;

use App\Domain\Account\Models\UserAddress;
use App\Domain\Billing\Data\CouponOutcome;
use App\Domain\Billing\Data\DeliveryChargeResolution;
use App\Domain\Billing\Exceptions\DeliveryChargeRefused;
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
        /** How the delivery charge was reached, before any coupon (D160); null when nothing is delivered or it is not priced. */
        public ?DeliveryChargeResolution $deliveryCharge = null,
        /** Why delivery to the address given cannot be priced: a `DeliveryChargeRefused` reason. */
        public ?string $deliveryProblem = null,
    ) {}

    /**
     * Whether the total holds what delivery costs. False until there is a
     * delivery address its charge can be worked out for (D160).
     */
    public function isDeliveryPriced(): bool
    {
        return $this->destination === WholesaleDestination::Warehouse || $this->deliveryCharge !== null;
    }

    /**
     * The delivery charge as a checkout says it: the zone, whether it is free
     * there, what a heavy order adds, and why it cannot be priced.
     *
     * @return array{delivery_priced: bool, delivery_area: string|null, delivery_free: bool, delivery_weight: array<string, mixed>|null, delivery_problem: string|null}
     */
    public function deliverySummary(): array
    {
        return [
            'delivery_priced' => $this->isDeliveryPriced(),
            'delivery_area' => $this->deliveryCharge?->area->label(),
            'delivery_free' => $this->deliveryCharge?->isFree() ?? false,
            'delivery_weight' => $this->deliveryCharge?->weightSummary(),
            'delivery_problem' => $this->deliveryProblemMessage(),
        ];
    }

    /** Why delivery to the address given cannot be priced, in words; null when it can. */
    public function deliveryProblemMessage(): ?string
    {
        return $this->deliveryProblem === null ? null : (string) __('wholesale.refused.'.$this->deliveryProblem);
    }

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
     * The address the checkout is set to: the one it is delivered to, which its
     * delivery is priced for, or the billing one when nothing is delivered.
     * None when its area could not be found: choosing the saved one again keeps
     * it with its area.
     */
    public function addressInUse(): ?UserAddress
    {
        if ($this->destination === WholesaleDestination::Warehouse) {
            return $this->billingAddress;
        }

        return $this->deliveryProblem === DeliveryChargeRefused::ADDRESS_UNRESOLVED ? null : $this->shippingAddress;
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
     * checks, the order has somewhere to be billed and delivered, and what
     * delivering it costs is known.
     */
    public function isReadyToConfirm(): bool
    {
        return $this->cart->isReadyForCheckout() && $this->destination !== null && $this->hasAddresses() && $this->isDeliveryPriced();
    }
}
