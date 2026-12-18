<?php

namespace App\Domain\Website\Data;

/**
 * How one signed POST to a store was answered, or why it was not sent (D85).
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
    /**
     * Why the store said no, when it says (storefront 1.5.0 and later):
     * `signature_mismatch`, `no_secret`, `stale_timestamp` or `missing_signature`.
     */
    public function storeReason(): ?string
    {
        $body = json_decode((string) $this->excerpt, true);
        $reason = is_array($body) ? ($body['reason'] ?? null) : null;

        return is_string($reason) && preg_match('/^[a-z_]{1,40}$/', $reason) === 1 ? $reason : null;
    }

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
