<?php

namespace App\Support\Errors;

use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Throw this instead of a bare `abort(403)` when somebody is refused for a
 * reason they can do something about: the error pop-up names the reason,
 * says what to do and offers the button that does it.
 *
 *   throw RestrictedAccess::because(ErrorKind::PackageFeature);
 *   throw RestrictedAccess::because(ErrorKind::InsufficientBalance, 'You need ৳500 more.');
 *
 * It is an ordinary HttpException, so anything that already handles a plain
 * `abort(403)` (tests, middleware, the framework's "don't report" list) treats
 * it the same way.
 */
class RestrictedAccess extends HttpException
{
    public function __construct(
        public readonly ErrorKind $kind,
        public readonly ?string $reason = null,
        public readonly ?ErrorAction $action = null,
        int $status = 403,
    ) {
        parent::__construct($status, $reason ?? $kind->value);
    }

    public static function because(ErrorKind $kind, ?string $reason = null, ?ErrorAction $action = null, int $status = 403): self
    {
        return new self($kind, $reason, $action, $status);
    }
}
