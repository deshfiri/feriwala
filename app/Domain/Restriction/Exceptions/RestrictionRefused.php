<?php

namespace App\Domain\Restriction\Exceptions;

use RuntimeException;

/**
 * Staff asked for a restriction change that cannot be made (D137). The message
 * is for the member of staff, against the field it concerns.
 */
class RestrictionRefused extends RuntimeException
{
    public function __construct(string $message, public readonly string $field = 'restrictions')
    {
        parent::__construct($message);
    }

    public static function notRestrictable(): self
    {
        return new self(__('restriction.refused.not_restrictable'));
    }

    public static function notOffered(string $feature): self
    {
        return new self(__('restriction.refused.not_offered', ['feature' => $feature]));
    }

    public static function alreadyRestricted(string $feature): self
    {
        return new self(__('restriction.refused.already', ['feature' => $feature]));
    }

    public static function endInPast(string $field): self
    {
        return new self(__('restriction.refused.end_in_past'), $field);
    }

    public static function endMissing(string $field): self
    {
        return new self(__('restriction.refused.end_missing'), $field);
    }

    public static function noLongerInForce(): self
    {
        return new self(__('restriction.refused.not_in_force'));
    }
}
