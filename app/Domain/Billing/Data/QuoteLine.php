<?php

namespace App\Domain\Billing\Data;

use App\Domain\Billing\Enums\AllocationType;
use App\Domain\Package\Data\PackagePrice;
use App\Support\Money\Money;

/**
 * One line of a checkout breakdown (§9).
 */
class QuoteLine
{
    public function __construct(
        public readonly AllocationType $type,
        public readonly Money $amount,
        public readonly ?string $description = null,
        /** The price without its offer, where one was taken off (D156). */
        public readonly ?Money $regular = null,
    ) {}

    public function label(): string
    {
        return $this->description ?? $this->type->label();
    }

    /**
     * What the payment and its invoice keep for good. A line sold on offer says
     * so, with the regular price as it was that day, because the package's own
     * price can change afterwards.
     */
    public function recordedDescription(): ?string
    {
        return $this->regular === null
            ? $this->description
            : (string) __('package.offer.recorded', [
                'line' => $this->label(),
                'percent' => $this->percentOff(),
                'price' => $this->regular->format(),
            ]);
    }

    public function percentOff(): ?int
    {
        return $this->regular === null ? null : PackagePrice::percentOff($this->regular, $this->amount);
    }

    /**
     * The amount as it affects the total — negative for a deduction.
     *
     * The stored amount stays positive; only this presentation flips it, so a
     * report summing discounts never has to guess at the sign.
     */
    public function signedAmount(): Money
    {
        return $this->type->isDeduction()
            ? $this->amount->negated()
            : $this->amount;
    }

    /**
     * @return array{type: string, label: string, amount: array<string, mixed>, is_deduction: bool, regular: array<string, mixed>|null, percent_off: int|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'label' => $this->label(),
            'amount' => $this->amount->jsonSerialize(),
            'is_deduction' => $this->type->isDeduction(),
            'regular' => $this->regular?->jsonSerialize(),
            'percent_off' => $this->percentOff(),
        ];
    }
}
