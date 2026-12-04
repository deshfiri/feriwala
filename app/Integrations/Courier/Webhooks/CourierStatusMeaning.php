<?php

namespace App\Integrations\Courier\Webhooks;

use App\Domain\Order\Enums\OrderCourierStatus;

/**
 * What one courier status means to Banij: where it moves the parcel (or
 * nowhere), and whether a person should look.
 */
final class CourierStatusMeaning
{
    public function __construct(
        public readonly ?OrderCourierStatus $target,
        public readonly bool $review = false,
    ) {}

    public static function move(OrderCourierStatus $target): self
    {
        return new self($target);
    }

    /** Known, but moves nothing: news only. */
    /**
     * A move that a person must still look at: a partial delivery, whose
     * undelivered goods come back as a return case (D50).
     */
    public static function moveAndReview(OrderCourierStatus $target): self
    {
        return new self($target, true);
    }

    public static function note(): self
    {
        return new self(null);
    }

    /** Known, moves nothing, and a person should look. */
    public static function review(): self
    {
        return new self(null, true);
    }
}
