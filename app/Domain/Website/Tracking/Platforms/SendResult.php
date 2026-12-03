<?php

namespace App\Domain\Website\Tracking\Platforms;

/**
 * What a platform said to one call: accepted or not, its HTTP status, why not,
 * and whether trying again later could help.
 */
final class SendResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $status,
        public readonly ?string $error = null,
        public readonly bool $retryable = false,
    ) {}

    public static function accepted(int $status = 200): self
    {
        return new self(true, $status);
    }

    /** A refusal that will refuse again: bad token, bad id, bad payload. */
    public static function refused(int $status, string $error): self
    {
        return new self(false, $status, mb_substr($error, 0, 1000), false);
    }

    /** The platform could not be reached, or was busy or failing on its side. */
    public static function unavailable(int $status, string $error): self
    {
        return new self(false, $status, mb_substr($error, 0, 1000), true);
    }

    public static function fromStatus(int $status, string $error): self
    {
        return $status === 0 || $status === 429 || $status >= 500
            ? self::unavailable($status, $error)
            : self::refused($status, $error);
    }
}
