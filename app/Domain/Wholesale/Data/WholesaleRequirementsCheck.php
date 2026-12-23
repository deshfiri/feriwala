<?php

namespace App\Domain\Wholesale\Data;

use App\Domain\Wholesale\WholesaleOrderRequirements;
use App\Support\Money\Money;

/**
 * Where an order stands against the wholesale minimum rules (D116), worked out
 * by {@see WholesaleOrderRequirements}: each rule, met or not, and what is
 * still missing, in words the partner can act on.
 */
final readonly class WholesaleRequirementsCheck
{
    public function __construct(
        public WholesaleMinimumRules $rules,
        /** The products' subtotal. */
        public Money $subtotal,
        /** All pieces together. */
        public int $quantity,
        /** Products (or variations) below their minimum. */
        public int $linesShort,
        public bool $amountMet,
        public bool $quantityMet,
        public bool $orderMet,
    ) {}

    public function perProductMet(): bool
    {
        return $this->linesShort === 0;
    }

    /** Every rule that applies is met: the order may be placed or saved. */
    public function met(): bool
    {
        return $this->perProductMet() && $this->orderMet;
    }

    /**
     * What is missing, one sentence each; one "met" sentence when nothing is.
     *
     * @return list<string>
     */
    public function messages(): array
    {
        if ($this->met()) {
            return $this->rules->enabled ? [__('wholesale.requirements.met')] : [];
        }

        $messages = [];

        if (! $this->perProductMet()) {
            $messages[] = $this->rules->enabled && $this->rules->perProduct !== null
                ? __('wholesale.requirements.per_product_short', ['min' => $this->rules->perProduct])
                : __('wholesale.requirements.product_minimum_short');
        }

        if (! $this->orderMet) {
            $parts = [];

            if ($this->rules->orderAmount !== null && ! $this->amountMet) {
                $parts[] = __('wholesale.requirements.more_amount', ['amount' => $this->rules->orderAmount->minus($this->subtotal)->format()]);
            }

            if ($this->rules->orderQuantity !== null && ! $this->quantityMet) {
                $parts[] = trans_choice('wholesale.requirements.more_items', $this->rules->orderQuantity - $this->quantity, ['count' => $this->rules->orderQuantity - $this->quantity]);
            }

            $joiner = $this->rules->logic === WholesaleMinimumRules::LOGIC_AND
                ? __('wholesale.requirements.and')
                : __('wholesale.requirements.or');

            $messages[] = __('wholesale.requirements.add_more', ['what' => implode(' '.$joiner.' ', $parts)]);
        }

        return $messages;
    }

    /**
     * For the cart, the checkout and the app. A rule that is off is null and
     * is not shown.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $rules = $this->rules;

        return [
            'enabled' => $rules->enabled,
            'met' => $this->met(),
            'logic' => $rules->logic,
            'per_product' => $rules->enabled && $rules->perProduct !== null ? [
                'minimum' => $rules->perProduct,
                'met' => $this->perProductMet(),
                'lines_short' => $this->linesShort,
            ] : null,
            'order_amount' => $rules->orderAmount !== null ? [
                'required' => $rules->orderAmount->jsonSerialize(),
                'current' => $this->subtotal->jsonSerialize(),
                'met' => $this->amountMet,
                'percent' => self::percent($this->subtotal->toDecimal(), $rules->orderAmount->toDecimal()),
            ] : null,
            'order_quantity' => $rules->orderQuantity !== null ? [
                'required' => $rules->orderQuantity,
                'current' => $this->quantity,
                'met' => $this->quantityMet,
                'percent' => self::percent((string) $this->quantity, (string) $rules->orderQuantity),
            ] : null,
            'messages' => $this->messages(),
        ];
    }

    /** How far along, 0 to 100 whole percent, worked out exactly here and never in the browser. */
    protected static function percent(string $current, string $required): int
    {
        if (! is_numeric($current) || ! is_numeric($required) || bccomp($required, '0', 2) !== 1) {
            return 100;
        }

        return (int) min(100, max(0, (int) bcdiv(bcmul($current, '100', 2), $required, 0)));
    }
}
