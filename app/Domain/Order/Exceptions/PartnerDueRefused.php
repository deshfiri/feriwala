<?php

namespace App\Domain\Order\Exceptions;

use RuntimeException;

/**
 * A due could not be added, lowered or cancelled as asked (D122): it is not one
 * Banij added, nothing of it is owed any more, or the new amount is not less
 * than what is owed. The message says which, in words staff can act on.
 */
class PartnerDueRefused extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
