<?php

namespace App\Domain\StoreUpdate\Exceptions;

use RuntimeException;

/** Something about a storefront version or its sending that may not be done now. */
class StoreUpdateRefused extends RuntimeException
{
    public static function because(string $key): self
    {
        return new self((string) __('store_updates.refused.'.$key));
    }
}
