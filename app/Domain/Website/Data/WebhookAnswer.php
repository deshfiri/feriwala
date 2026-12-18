<?php

namespace App\Domain\Website\Data;

/**
 * How one signed POST to a store was answered, or why it was not sent (D82).
 */
final readonly class WebhookAnswer
{
    public const NO_ENDPOINT = 'No active webhook endpoint.';

    public const ADDRESS_REFUSED = 'The webhook address does not resolve to a public address.';

    public const DNS_LOOKUP_FAILED = 'The webhook address could not be looked up just now.';

    public function __construct(
        public ?int $status,
        public ?string $excerpt,
        public ?string $error,
        public ?string $location,
        public int $durationMs,
    ) {}

    public static function notSent(string $error): self
    {
        return new self(null, null, $error, null, 0);
    }

    public function landed(): bool
    {
        return $this->status !== null && $this->status >= 200 && $this->status < 300;
    }

    /** The store says the signature is wrong: it holds another secret (or its clock is far out). */
    public function refusedSignature(): bool
    {
        return $this->status === 401 && str_contains((string) $this->excerpt, 'invalid_signature');
    }

    /** What went wrong, in one line, for the delivery record and support. */
    public function failure(): string
    {
        return match (true) {
            $this->error !== null => $this->error,
            $this->location !== null => 'The storefront answered '.$this->status.' (moved to '.$this->location.').',
            default => 'The storefront answered '.$this->status.'.',
        };
    }
}
