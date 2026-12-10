<?php

namespace App\Support\Errors;

use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Throw this instead of a bare `abort(403)` when somebody is refused for a
 * reason they can do something about: the error pop-up names the reason,
 * says what to do and offers the button that does it.
 *
 *   throw RestrictedAccess::because(ErrorKind::PackageFeature);
 *   throw RestrictedAccess::because(ErrorKind::InsufficientBalance, 'You need ৳500 more.');
 */
class RestrictedAccess extends RuntimeException implements HttpExceptionInterface
{
    public function __construct(
        public readonly ErrorKind $kind,
        public readonly ?string $reason = null,
        public readonly ?ErrorAction $action = null,
        protected int $status = 403,
    ) {
        parent::__construct($reason ?? $kind->value);
    }

    public static function because(ErrorKind $kind, ?string $reason = null, ?ErrorAction $action = null, int $status = 403): self
    {
        return new self($kind, $reason, $action, $status);
    }

    public function getStatusCode(): int
    {
        return $this->status;
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return [];
    }
}
