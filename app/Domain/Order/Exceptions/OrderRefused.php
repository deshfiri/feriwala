<?php

namespace App\Domain\Order\Exceptions;

use App\Domain\Order\Models\Order;
use RuntimeException;

/**
 * An order step the rules do not allow, refused before anything is kept (§14).
 *
 * Each refusal says what to do about it, in the reader's language, and names the
 * field it belongs to.
 */
class OrderRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    /** Payment starts only from a checkout the person has confirmed. */
    public static function checkoutNotConfirmed(): self
    {
        return new self(__('orders.refused.checkout_not_confirmed'), 'confirmation');
    }

    /** What the person agreed to is no longer what the server prices now. */
    public static function checkoutChanged(): self
    {
        return new self(__('wholesale.refused.checkout_changed'), 'fingerprint');
    }

    /**
     * An outstanding KYC re-verification blocks new wholesale orders (§7.4).
     *
     * The message is the account holder's, never the reviewer's internal
     * reason for asking (§7.3): they are told verification is outstanding and
     * by when, not what was suspected.
     */
    public static function kycReverificationOutstanding(string $message): self
    {
        return new self($message, 'kyc');
    }

    public static function cartNotReady(): self
    {
        return new self(__('wholesale.refused.cart_not_ready'), 'cart');
    }

    public static function addressesMissing(): self
    {
        return new self(__('wholesale.refused.addresses_missing'), 'addresses');
    }

    /** What delivery to the address costs cannot be worked out (D160). */
    public static function deliveryNotPriced(string $message): self
    {
        return new self($message, 'addresses');
    }

    public static function paymentMethodUnavailable(): self
    {
        return new self(__('wholesale.refused.payment_method_unavailable'), 'payment_method');
    }

    /** The wallet holds less than the order's payment. */
    public static function walletInsufficient(): self
    {
        return new self(__('orders.refused.wallet_insufficient'), 'payment_method');
    }

    /** No wallet to pay from, or one that cannot be spent right now. */
    public static function walletUnavailable(): self
    {
        return new self(__('orders.refused.wallet_unavailable'), 'payment_method');
    }

    /** The old gateway confirmed the money; switching would risk taking it twice. */
    public static function alreadyPaidElsewhere(): self
    {
        return new self(__('orders.refused.already_paid_elsewhere'), 'payment_method');
    }

    /** The Platform fee changed while it waited for payment: closed, to be placed again at the new total (D140). */
    public static function platformFeeChanged(): self
    {
        return new self(__('orders.refused.platform_fee_changed'), 'platform_fee');
    }

    /** Whether it was {@see platformFeeChanged()}: the order is closed, and what it held is back in the cart. */
    public function isPlatformFeeChanged(): bool
    {
        return $this->field === 'platform_fee';
    }

    public static function nothingToPay(): self
    {
        return new self(__('orders.refused.nothing_to_pay'), 'cart');
    }

    /** The central stock for a line went between the checkout and the order. */
    public static function stockUnavailable(): self
    {
        return new self(__('orders.refused.stock_unavailable'), 'stock');
    }

    /** The coupon's last use went between the checkout and the order. */
    public static function couponUnavailable(string $message): self
    {
        return new self($message, 'coupon');
    }

    /** This cart already has an order waiting for its payment. */
    public static function awaitingPayment(): self
    {
        return new self(__('orders.refused.awaiting_payment'), 'order');
    }

    /** Only an order still waiting for its payment can be paid for or cancelled. */
    public static function notAwaitingPayment(): self
    {
        return new self(__('orders.refused.not_awaiting_payment'), 'order');
    }

    /** The time to pay for this order has run out, or stands still while staff have it on hold. */
    public static function paymentWindowClosed(Order $order): self
    {
        return new self(__($order->isOnHold() ? 'orders.refused.on_hold' : 'orders.refused.payment_window_closed'), 'order');
    }

    /** The gateway is still confirming this payment; nothing may close it now. */
    public static function paymentInFlight(): self
    {
        return new self(__('orders.refused.payment_in_flight'), 'order');
    }

    /** The gateway cannot say whether it was paid there, so nothing about the order may change yet. */
    public static function paymentUnconfirmed(): self
    {
        return new self(__('orders.refused.payment_unconfirmed'), 'order');
    }

    /** A Partner-owned payment whose receivable snapshot is missing: the gateway is not contacted (D36). */
    public static function partnerGatewayNotReady(): self
    {
        return new self(__('orders.refused.partner_gateway_not_ready'), 'order');
    }

    /** A payment taken at the Partner's own gateway is never moved to another one (D36). */
    public static function partnerGatewayLocked(): self
    {
        return new self(__('orders.refused.partner_gateway_locked'), 'payment_method');
    }

    /** Too many people are ordering the same stock at once; trying again works. */
    public static function busy(): self
    {
        return new self(__('orders.refused.busy'), 'stock');
    }
}
