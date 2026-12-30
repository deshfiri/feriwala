<?php

namespace App\Domain\Account\Exceptions;

use RuntimeException;

/**
 * The text with a verification code could not go out: the provider could not be
 * reached or has nothing to sign in with, or it refused the message.
 *
 * Raised rather than swallowed, so the screen can say that no code is coming.
 */
class CodeNotSent extends RuntimeException {}
