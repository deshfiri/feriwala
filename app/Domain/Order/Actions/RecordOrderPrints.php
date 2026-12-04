<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Models\Order;
use App\Domain\Order\Models\OrderPrint;
use App\Models\User;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Note that these orders' invoices or labels were just printed, as one print
 * job. A reprint is recorded the same way: another row, never a changed one.
 */
class RecordOrderPrints
{
    /**
     * @param  iterable<Order>  $orders
     * @return string the print job's id
     */
    public function handle(iterable $orders, string $kind, ?User $printer): string
    {
        if (! in_array($kind, OrderPrint::KINDS, true)) {
            throw new InvalidArgumentException("Unknown print kind [{$kind}].");
        }

        $batch = (string) Str::ulid();
        $now = now();
        $rows = [];

        foreach ($orders as $order) {
            $rows[$order->id] = [
                'order_id' => $order->id,
                'kind' => $kind,
                'batch' => $batch,
                'printed_by' => $printer?->id,
                'printed_at' => $now,
            ];
        }

        if ($rows !== []) {
            OrderPrint::query()->insert(array_values($rows));
        }

        return $batch;
    }
}
