<?php

namespace App\Domain\Account\Data;

use App\Support\Money\Money;

/**
 * One thing still open between Banij and a Partner or a Vendor, which keeps the
 * account from being closed (D148): how many there are, what they come to when
 * that is known, and the staff page they are settled on.
 */
final readonly class UnsettledItem
{
    /**
     * @param  string  $key  a line of `account.closure.unsettled`
     */
    public function __construct(
        public string $key,
        public ?int $count = null,
        public ?Money $amount = null,
        public ?string $url = null,
    ) {}

    /** Whether there is anything of it at all. */
    public function isOpen(): bool
    {
        return ($this->count ?? 0) > 0 || $this->amount?->isPositive() === true;
    }

    public function label(): string
    {
        return __('account.closure.unsettled.'.$this->key);
    }

    /** The amount when there is one to name, otherwise how many. */
    public function value(): string
    {
        return $this->amount?->isPositive() === true ? $this->amount->jsonSerialize()['formatted'] : (string) $this->count;
    }

    /**
     * The list as one sentence says it: "Withdrawals in progress (৳500.00), …".
     *
     * @param  list<self>  $items
     */
    public static function sentence(array $items): string
    {
        return implode(', ', array_map(fn (self $item): string => $item->label().' ('.$item->value().')', $items));
    }

    /**
     * @return array{key: string, label: string, count: int|null, amount: array<string, mixed>|null, url: string|null}
     */
    public function toArray(bool $mayOpen): array
    {
        return [
            'key' => $this->key,
            'label' => $this->label(),
            'count' => $this->count,
            'amount' => $this->amount?->isPositive() === true ? $this->amount->jsonSerialize() : null,
            'url' => $mayOpen ? $this->url : null,
        ];
    }
}
