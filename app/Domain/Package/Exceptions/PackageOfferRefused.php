<?php

namespace App\Domain\Package\Exceptions;

use InvalidArgumentException;

/**
 * An offer that cannot be saved as given (D156), with each message beside the
 * field it belongs to.
 */
final class PackageOfferRefused extends InvalidArgumentException
{
    /**
     * @param  non-empty-array<string, string>  $errors  form field => what is wrong
     */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
