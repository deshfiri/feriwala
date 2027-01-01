<?php

namespace App\Domain\Wholesale\Exceptions;

use RuntimeException;

/**
 * A checkout step the rules do not allow, refused before anything is written
 * (§14).
 *
 * Each refusal says what to do about it, in the reader's language, and names the
 * field it belongs to.
 */
class CheckoutRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field)
    {
        parent::__construct($message);
    }

    /**
     * A cart with a problem on a line, a price not yet accepted, or nothing in it
     * does not go on to checkout.
     */
    public static function cartNotReady(): self
    {
        return new self(__('wholesale.refused.cart_not_ready'), 'cart');
    }

    public static function destinationMissing(): self
    {
        return new self(__('wholesale.refused.destination_missing'), 'destination');
    }

    public static function billingAddressMissing(): self
    {
        return new self(__('wholesale.refused.billing_address_missing'), 'addresses');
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

    /**
     * Only a gateway that is switched on, configured and takes this currency is a
     * way to pay.
     */
    public static function billingAddressIncomplete(): self
    {
        return new self(__('wholesale.refused.billing_address_incomplete'), 'addresses');
    }

    public static function paymentMethodUnavailable(): self
    {
        return new self(__('wholesale.refused.payment_method_unavailable'), 'payment_method');
    }

    /** The wallet holds less than what this order charges today. */
    public static function walletInsufficient(): self
    {
        return new self(__('orders.refused.wallet_insufficient'), 'payment_method');
    }

    /** Part from the wallet, but the wallet has nothing it can spend (D138). */
    public static function walletEmpty(): self
    {
        return new self(__('wholesale.refused.wallet_empty'), 'payment_method');
    }

    /** Part from the wallet, but the wallet now covers the whole order: pay it all from there (D138). */
    public static function walletCoversAll(): self
    {
        return new self(__('wholesale.refused.wallet_covers_all'), 'payment_method');
    }

    /** The wallet can spend another amount than the person was shown (D138). */
    public static function walletChanged(): self
    {
        return new self(__('wholesale.refused.wallet_changed'), 'payment_method');
    }

    /**
     * What the person agreed to is no longer what the server prices now.
     */
    public static function changed(): self
    {
        return new self(__('wholesale.refused.checkout_changed'), 'fingerprint');
    }
}
