<?php

namespace App\Domain\Order\Exceptions;

use App\Support\Money\Money;
use RuntimeException;

/**
 * An order revision the rules do not allow, refused before anything is kept (D38).
 *
 * Each refusal carries a stable `refusal` code — what the screen keys its
 * explanation on — and a message in the reader's language that says what to
 * do instead.
 */
class OrderRevisionRefused extends RuntimeException
{
    public function __construct(public readonly string $refusal, string $message, public readonly string $field = 'revision')
    {
        parent::__construct($message);
    }

    public static function because(string $refusal, string $field = 'revision'): self
    {
        return new self($refusal, __("orders.revision.refused.{$refusal}"), $field);
    }

    /**
     * A Conditional account's wallet does not cover the order as it would be
     * after the change (D67): the wholesale price and delivery it must cover.
     */
    public static function walletCover(Money $required, Money $available): self
    {
        return new self('wallet_cover', __('orders.revision.refused.wallet_cover', [
            'required' => $required->format(),
            'available' => $available->format(),
        ]), 'lines');
    }

    /**
     * A change to a paid wholesale order adds more than the business's wallet
     * can pay (D70): the amount, what is there, and what is missing.
     */
    public static function walletShort(Money $due, Money $available): self
    {
        return new self('wallet_short', __('orders.revision.refused.wallet_short', [
            'due' => $due->format(),
            'available' => $available->format(),
            'short' => $due->minus($available)->format(),
        ]), 'wallet');
    }

    /** Someone else revised the order since this one was prepared. */
    public static function changed(): self
    {
        return self::because('revision_changed');
    }

    public static function nothingChanged(): self
    {
        return self::because('nothing_changed');
    }

    public static function busy(): self
    {
        return self::because('busy');
    }
}
