<?php

use App\Domain\Order\Enums\CourierReturnStatus;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Models\CourierReturn;
use App\Domain\Order\Models\Order;
use Illuminate\Database\Migrations\Migration;

/**
 * A failed delivery whose parcel is back, with no money of the customer's left to give
 * back, reads "Returned" (D158). The word is kept on the order, so the parcels received
 * before this are worked out again. Nothing else about their orders changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Order::query()
            ->where('stage', OrderStage::DeliveryFailed->value)
            ->whereIn('id', CourierReturn::query()->where('status', CourierReturnStatus::Received->value)->select('order_id'))
            ->chunkById(200, function ($orders): void {
                foreach ($orders as $order) {
                    $order->refreshStage();
                }
            });
    }

    public function down(): void
    {
        // The word follows the parcel; there is nothing to put back.
    }
};
