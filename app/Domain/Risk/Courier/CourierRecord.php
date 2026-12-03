<?php

namespace App\Domain\Risk\Courier;

/**
 * One courier company's word on a customer (D47). A figure it did not give is
 * null and is never guessed: nothing known is not the same as nothing bad.
 */
readonly class CourierRecord
{
    public function __construct(
        public string $courier,
        public ?int $total = null,
        public ?int $delivered = null,
        public ?int $returned = null,
        /** Of its parcels that ended, how many in a hundred were delivered. */
        public ?int $successRate = null,
        /** The courier's own word where it gives no figures ("good_customer"). */
        public ?string $rating = null,
        public int $reports = 0,
    ) {}

    /**
     * From counts, with the rate worked out from them.
     */
    public static function counted(string $courier, int $total, int $delivered, ?int $returned = null, ?string $rating = null): self
    {
        $total = max(0, $total);
        $delivered = max(0, min($delivered, $total));

        return new self(
            courier: $courier,
            total: $total,
            delivered: $delivered,
            returned: $returned === null ? $total - $delivered : max(0, $returned),
            successRate: $total === 0 ? null : intdiv($delivered * 100 + intdiv($total, 2), $total),
            rating: $rating,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'courier' => $this->courier,
            'total' => $this->total,
            'delivered' => $this->delivered,
            'returned' => $this->returned,
            'success_rate' => $this->successRate,
            'rating' => $this->rating,
            'reports' => $this->reports,
        ];
    }

    /**
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $whole = fn (string $key): ?int => is_numeric($stored[$key] ?? null) ? (int) $stored[$key] : null;

        return new self(
            courier: (string) ($stored['courier'] ?? ''),
            total: $whole('total'),
            delivered: $whole('delivered'),
            returned: $whole('returned'),
            successRate: $whole('success_rate'),
            rating: is_string($stored['rating'] ?? null) ? $stored['rating'] : null,
            reports: $whole('reports') ?? 0,
        );
    }
}
