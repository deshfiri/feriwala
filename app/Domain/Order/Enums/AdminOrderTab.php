<?php

namespace App\Domain\Order\Enums;

use Illuminate\Support\Collection;

/**
 * The tabs across the top of the order lists: "All", then one per stage
 * (D50) — the seven steps in order, then the exceptions.
 *
 * Nothing of its own is stored: a tab shows the orders whose stage it names,
 * and an order moves between tabs only because one of its tracks moved.
 */
enum AdminOrderTab: string
{
    case All = 'all';
    case Pending = 'pending';
    case Confirmed = 'confirmed';
    case Processing = 'processing';
    case Packed = 'packed';
    case Shipped = 'shipped';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case OnHold = 'on_hold';
    case DeliveryFailed = 'delivery_failed';
    case PartiallyDelivered = 'partially_delivered';
    case ExchangeRequested = 'exchange_requested';
    case Exchanged = 'exchanged';
    case Returned = 'returned';
    case Cancelled = 'cancelled';

    /** Wholesale purchases kept at Banij Warehouse (D34, amended 2026-12-14). */
    case Stored = 'stored';

    /**
     * The board of tabs, in order, for a page: "All", the steps, then the exceptions.
     *
     * @return list<array{value: string, kind: 'all'|'step'|'exception'}>
     */
    public static function board(): array
    {
        return array_map(fn (self $tab) => [
            'value' => $tab->value,
            'kind' => $tab->stage() === null ? 'all' : ($tab->stage()->isStep() ? 'step' : 'exception'),
        ], self::cases());
    }

    /**
     * How many orders each tab holds, from how many stand at each stage.
     *
     * @param  Collection<string, int>  $byStage
     * @return array<string, int>
     */
    public static function countsFrom(Collection $byStage): array
    {
        $counts = [];

        foreach (self::cases() as $tab) {
            $stage = $tab->stage();
            $counts[$tab->value] = $stage === null ? (int) $byStage->sum() : (int) ($byStage[$stage->value] ?? 0);
        }

        return $counts;
    }

    /**
     * The stage this tab shows; null for "All".
     */
    public function stage(): ?OrderStage
    {
        return $this === self::All ? null : OrderStage::from($this->value);
    }
}
