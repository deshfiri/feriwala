<?php

namespace App\Domain\Account\Exceptions;

use RuntimeException;

/**
 * A verified registration that cannot become an account any more (D152):
 * its time ran out, or somebody else registered the same address or number
 * first. The message says what to do instead.
 */
class RegistrationRefused extends RuntimeException
{
    private function __construct(public readonly string $refusal, string $message)
    {
        parent::__construct($message);
    }

    public static function because(string $refusal): self
    {
        return new self($refusal, __("auth.verify.refused.{$refusal}"));
    }
}
