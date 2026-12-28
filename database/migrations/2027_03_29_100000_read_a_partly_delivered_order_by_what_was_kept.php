<?php

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Models\Order;
use Illuminate\Database\Migrations\Migration;

/**
 * A partly delivered order reads by what the customer kept (D74, amended 2026-12-28):
 * "Delivery failed" when that was nothing, "Delivered" when it was everything. The words
 * are kept on the order, so the ones counted before this are worked out again. Nothing
 * else about them changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Order::query()
            ->where('delivery_status', OrderDeliveryStatus::PartiallyDelivered->value)
            ->chunkById(200, function ($orders): void {
                foreach ($orders as $order) {
                    $order->refreshStage();
                }
            });
    }

    public function down(): void
    {
        // The words follow the counts; there is nothing to put back.
    }
};
