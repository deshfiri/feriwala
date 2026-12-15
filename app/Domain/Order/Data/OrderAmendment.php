<?php

namespace App\Domain\Order\Data;

/**
 * Everything staff asked to change about an order in one go, from the Order
 * Details editor (D38, amended 2026-11-26): who it is for and where it goes, and —
 * for a Storefront or wholesale order — its lines, prices, discount and delivery
 * charge. A wholesale order may also carry one additional charge (D70).
 *
 * Amounts arrive as the exact decimal strings typed; nothing here is a price
 * until the action has priced it.
 */
final readonly class OrderAmendment
{
    /**
     * @param  list<array{id: string|null, sku: string|null, quantity: int, unit_price: string|null}>|null  $lines  every line the order should have afterwards; null leaves the lines alone
     * @param  string|null  $discount  the order discount; null leaves it alone
     * @param  string|null  $delivery  the delivery charge; null leaves it alone
     * @param  string|null  $extraCharge  the additional charge; null leaves it alone
     * @param  string|null  $extraChargeLabel  what the additional charge is for
     * @param  string|null  $expectedTotal  the new total the person was shown before saving; saving is refused if it no longer comes to that (D70)
     */
    public function __construct(
        public OrderDetailsRevision $details,
        public ?array $lines,
        public ?string $discount,
        public ?string $delivery,
        public bool $passwordConfirmed = false,
        public bool $twoFactorEnabled = false,
        public ?string $extraCharge = null,
        public ?string $extraChargeLabel = null,
        public ?string $expectedTotal = null,
    ) {}

    public function changesMoney(): bool
    {
        return $this->lines !== null || $this->discount !== null || $this->delivery !== null || $this->extraCharge !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function toSnapshot(): array
    {
        return [
            ...$this->details->toSnapshot(),
            'lines' => $this->lines,
            'discount' => $this->discount,
            'delivery' => $this->delivery,
            ...($this->extraCharge === null ? [] : ['extra_charge' => $this->extraCharge, 'extra_charge_label' => $this->extraChargeLabel]),
        ];
    }

    /**
     * The same request, read back from {@see toSnapshot()} — a change a business
     * asked for and is finishing after adding money or paying online (D70).
     *
     * @param  array<string, mixed>  $snapshot
     */
    public static function fromSnapshot(array $snapshot, string $reason, int $baseRevision, string $idempotencyKey): self
    {
        $text = fn (string $key): ?string => isset($snapshot[$key]) && is_scalar($snapshot[$key]) ? (string) $snapshot[$key] : null;
        $fields = fn (string $key): array => is_array($snapshot[$key] ?? null) ? $snapshot[$key] : [];

        return new self(
            details: new OrderDetailsRevision(
                customer: $fields('customer'),
                shippingAddress: $fields('shipping_address'),
                billingAddress: $fields('billing_address'),
                customerNote: $text('customer_note'),
                noteGiven: ($snapshot['note_given'] ?? false) === true,
                reason: $reason,
                internalNote: null,
                baseRevision: $baseRevision,
                idempotencyKey: $idempotencyKey,
            ),
            lines: is_array($snapshot['lines'] ?? null) ? array_values($snapshot['lines']) : null,
            discount: $text('discount'),
            delivery: $text('delivery'),
            extraCharge: $text('extra_charge'),
            extraChargeLabel: $text('extra_charge_label'),
        );
    }
}
