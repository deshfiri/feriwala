<?php

namespace App\Domain\Account\Exceptions;

use RuntimeException;

/**
 * One address or number has been sent as many codes as it may have for now
 * (D152). Unlike {@see ResendTooSoon}, waiting a minute does not help.
 */
class TooManyCodes extends RuntimeException
{
    public function __construct(public readonly int $secondsRemaining)
    {
        parent::__construct(__('auth.verify.too_many', ['minutes' => $this->minutes()]));
    }

    public function minutes(): int
    {
        return max(1, (int) ceil($this->secondsRemaining / 60));
    }
}
