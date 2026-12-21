<?php

namespace App\Domain\Order\Exceptions;

use RuntimeException;

/**
 * Something the shop asked of an unfinished order that cannot be done now (D98),
 * in words for them.
 */
class UnfinishedOrderRefused extends RuntimeException
{
    /** @param  array<string, int|string>  $with */
    public static function because(string $reason, array $with = []): self
    {
        return new self((string) __('unfinished_orders.refused.'.$reason, $with));
    }
}
