<?php

namespace App\Domain\Kyc\Exceptions;

use InvalidArgumentException;

/**
 * A verification update that names nothing to ask for, or something its batch
 * does not ask for. Shown beside the list it came from.
 */
final class InvalidKycRequestItems extends InvalidArgumentException {}
