<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When an order's stage last changed (D58): what stuck-order alerts measure.
 *
 * Existing orders take the latest moment any of their tracks or their return
 * case moved, so an order that has been sitting still keeps the age it has.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestampTz('stage_changed_at')->nullable();
            $table->index(['stage', 'stage_changed_at']);
        });

        DB::statement(<<<'SQL'
            UPDATE orders SET stage_changed_at = GREATEST(
                (SELECT max(changed_at) FROM order_status_history h WHERE h.order_id = orders.id),
                (SELECT max(changed_at) FROM order_fulfillment_status_history h WHERE h.order_id = orders.id),
                (SELECT max(changed_at) FROM order_delivery_status_history h WHERE h.order_id = orders.id),
                (SELECT max(changed_at) FROM order_courier_status_history h WHERE h.order_id = orders.id),
                (SELECT max(h.changed_at) FROM order_return_status_history h
                    JOIN order_returns r ON r.id = h.order_return_id WHERE r.order_id = orders.id),
                orders.placed_at,
                orders.created_at
            )
        SQL);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['stage', 'stage_changed_at']);
            $table->dropColumn('stage_changed_at');
        });
    }
};
