<?php

namespace App\Domain\Billing\Exceptions;

use InvalidArgumentException;

/**
 * A package coupon that cannot be saved as given (D118), with the field the
 * message belongs beside.
 */
final class CouponRefused extends InvalidArgumentException
{
    public function __construct(public readonly string $field, string $message)
    {
        parent::__construct($message);
    }
}
