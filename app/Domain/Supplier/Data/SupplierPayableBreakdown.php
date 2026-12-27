<?php

namespace App\Domain\Supplier\Data;

use App\Domain\Supplier\Enums\PayableReversalKind;
use App\Domain\Supplier\Queries\SupplierPayableBreakdowns;
use App\Support\Money\Money;

/**
 * What one vendor payable comes to, line by line (D131, D140): the goods Banij asked
 * for, the units taken off them, the Platform fee on what is left, and what the vendor
 * gets. Worked out by {@see SupplierPayableBreakdowns} alone, so the vendor's pages,
 * the staff pages and the app never say two different things.
 */
final readonly class SupplierPayableBreakdown
{
    /** Banij paid it. */
    public const PAID = 'paid';

    /** Banij has yet to pay it. */
    public const WAITING = 'waiting';

    /** Given up, or gone back before it was paid. */
    public const CLOSED = 'closed';

    /**
     * @param  self::PAID|self::WAITING|self::CLOSED  $state
     * @param  Money  $goods  every unit asked for, at the agreed rate
     * @param  list<array{kind: PayableReversalKind, quantity: int, amount: Money}>  $takenOff  units not approved, claimed back or returned
     * @param  Money  $standing  the goods still standing, which the Platform fee is on
     * @param  string|null  $feePercent  the Platform fee's rate as people read it, null when it has none
     * @param  Money  $net  what the vendor gets
     */
    public function __construct(
        public string $state,
        public Money $goods,
        public array $takenOff,
        public Money $standing,
        public ?string $feePercent,
        public Money $fee,
        public Money $net,
    ) {}

    /** What of it Banij has paid. */
    public function settled(): Money
    {
        return $this->state === self::PAID ? $this->net : Money::zero($this->net->currency);
    }

    /** What of it Banij has yet to pay. */
    public function outstanding(): Money
    {
        return $this->state === self::WAITING ? $this->net : Money::zero($this->net->currency);
    }

    /** Whether there is a Platform fee to show: one that comes to nothing is no line at all. */
    public function hasFee(): bool
    {
        return $this->feePercent !== null && ! $this->fee->isZero();
    }

    /**
     * The lines as the vendor's and the staff pages draw them.
     *
     * @return array{
     *     state: string,
     *     goods: array<string, mixed>,
     *     taken_off: list<array{label: string, quantity: int, amount: array<string, mixed>}>,
     *     platform_fee: array{percent: string, base: array<string, mixed>, amount: array<string, mixed>}|null,
     *     net: array<string, mixed>,
     * }
     */
    public function toArray(): array
    {
        return [
            'state' => $this->state,
            'goods' => $this->goods->jsonSerialize(),
            'taken_off' => array_map(fn (array $line): array => [
                'label' => __('supplier.payables.reversal_kinds.'.$line['kind']->value),
                'quantity' => $line['quantity'],
                'amount' => $line['amount']->jsonSerialize(),
            ], $this->takenOff),
            'platform_fee' => ! $this->hasFee() ? null : [
                'percent' => (string) $this->feePercent,
                'base' => $this->standing->jsonSerialize(),
                'amount' => $this->fee->jsonSerialize(),
            ],
            'net' => $this->net->jsonSerialize(),
        ];
    }
}
