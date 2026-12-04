<?php

namespace App\Domain\Cases\Queries;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderReturn;
use App\Models\User;
use App\Support\Money\Money;
use Illuminate\Support\Facades\Gate;

/**
 * The returns and exchanges on one order, for staff reading the order (D35):
 * who asked and why, who bears it, what it costs, what came back, the
 * replacement it sent, and when — each opening on its own case page.
 *
 * The case page stays the one place a case is worked; this is the order's
 * side of the link. A case the reader may not see is left out, not shown in
 * part.
 */
class AdminOrderCases
{
    /**
     * @return list<array<string, mixed>>
     */
    public function forOrder(Order $order, User $viewer): array
    {
        return array_values(OrderReturn::query()
            ->where('order_id', $order->id)
            ->with(['exchangeOrder:id,public_id,reference', 'previousExchange:id,public_id,exchange_number,reference', 'items'])
            ->orderByDesc('id')
            ->get()
            ->filter(fn (OrderReturn $case) => Gate::forUser($viewer)->allows('view', $case))
            ->map(fn (OrderReturn $case) => $this->row($case))
            ->all());
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(OrderReturn $case): array
    {
        $kind = $case->isExchange() ? 'exchange' : 'return';
        $charges = array_values(array_filter([$case->return_charge, $case->isExchange() ? $case->exchange_delivery_charge : null], fn ($part) => $part instanceof Money));
        $total = array_reduce($charges, fn (?Money $sum, Money $part) => $sum === null ? $part : $sum->plus($part));

        return [
            'id' => $case->public_id,
            'reference' => $case->reference,
            'exchange_number' => $case->exchange_number,
            'kind' => $kind,
            'kind_label' => (string) __('cases.kinds.'.$kind),
            'status' => $case->status->value,
            'status_label' => $case->status->label(),
            'status_tone' => $case->status->tone(),
            'reason' => $case->reason->label(),
            'initiator' => $case->initiated_by_type?->label(),
            'responsibility' => $case->responsible_party?->label(),
            'quantity' => (int) $case->items->sum('quantity'),
            'charges' => $total?->jsonSerialize(),
            'refund' => $case->refund_amount?->jsonSerialize(),
            'exchange_order' => $case->exchangeOrder === null ? null : [
                'reference' => $case->exchangeOrder->reference,
                'url' => route('admin.orders.show', $case->exchangeOrder->public_id),
            ],
            'previous_exchange' => $case->previousExchange === null ? null : ($case->previousExchange->exchange_number ?? $case->previousExchange->reference),
            'requested_at' => $case->created_at?->toIso8601String(),
            'updated_at' => $case->updated_at?->toIso8601String(),
            'url' => route('admin.cases.returns.show', $case->public_id),
        ];
    }
}
