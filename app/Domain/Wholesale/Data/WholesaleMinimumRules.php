<?php

namespace App\Domain\Wholesale\Data;

use App\Domain\Catalog\Models\Product;
use App\Support\Money\Currency;
use App\Support\Money\Money;

/**
 * The wholesale minimum order rules, as one set of values (D116).
 *
 * Read from Admin → Settings → Wholesale order settings for a cart, and kept
 * on an order when it is placed, so a later change to the settings never
 * reaches back into an order already confirmed.
 *
 * A rule that is switched off is null here; with the whole set switched off
 * every rule is, and a product only has to be ordered at its own minimum.
 */
final readonly class WholesaleMinimumRules
{
    public const LOGIC_OR = 'or';

    public const LOGIC_AND = 'and';

    public function __construct(
        public bool $enabled,
        /** Every product (each variation on its own) at least this many pieces. */
        public ?int $perProduct,
        /** The products' subtotal at least this, before delivery, fees and tax. */
        public ?Money $orderAmount,
        /** All products together at least this many pieces. */
        public ?int $orderQuantity,
        /** How the two order-wide rules combine: or | and. */
        public string $logic,
    ) {}

    /** No minimums at all: what an order placed before D116 was held to. */
    public static function none(): self
    {
        return new self(false, null, null, null, self::LOGIC_OR);
    }

    /**
     * @param  array<string, mixed>|null  $saved
     */
    public static function fromArray(?array $saved): self
    {
        if ($saved === null || ($saved['enabled'] ?? false) !== true) {
            return self::none();
        }

        $amount = $saved['order_amount'] ?? null;

        return new self(
            enabled: true,
            perProduct: is_int($saved['per_product'] ?? null) && $saved['per_product'] >= 1 ? $saved['per_product'] : null,
            orderAmount: is_string($amount) && is_numeric($amount) ? Money::fromDecimal($amount, Currency::BDT) : null,
            orderQuantity: is_int($saved['order_quantity'] ?? null) && $saved['order_quantity'] >= 1 ? $saved['order_quantity'] : null,
            logic: ($saved['logic'] ?? null) === self::LOGIC_AND ? self::LOGIC_AND : self::LOGIC_OR,
        );
    }

    /**
     * As kept on an order: only the rules that were switched on.
     *
     * @return array{enabled: bool, per_product: int|null, order_amount: string|null, order_quantity: int|null, logic: string}
     */
    public function toArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'per_product' => $this->perProduct,
            'order_amount' => $this->orderAmount?->toDecimal(),
            'order_quantity' => $this->orderQuantity,
            'logic' => $this->logic,
        ];
    }

    /**
     * The fewest pieces of this product one wholesale order may hold: the
     * product's own minimum, or the setting's when that is higher, and never
     * less than one.
     */
    public function minimumFor(Product $product): int
    {
        return max(1, (int) $product->min_order_quantity, $this->enabled ? ($this->perProduct ?? 1) : 1);
    }

    /** Whether any order-wide rule (amount, quantity) applies. */
    public function hasOrderRules(): bool
    {
        return $this->enabled && ($this->orderAmount !== null || $this->orderQuantity !== null);
    }
}
