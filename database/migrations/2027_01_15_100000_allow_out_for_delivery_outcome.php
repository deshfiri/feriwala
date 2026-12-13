<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Out for delivery" is one of the four outcomes staff record on a shipped
 * order (D55, amended 2026-12-14), so the outcome check allows it. Every
 * value recorded before stays allowed.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE order_delivery_outcomes DROP CONSTRAINT order_delivery_outcomes_outcome_known;
            ALTER TABLE order_delivery_outcomes ADD CONSTRAINT order_delivery_outcomes_outcome_known CHECK (
                outcome IN ('shipped', 'in_transit', 'out_for_delivery', 'delivered', 'partially_delivered',
                            'delivery_charge_collected', 'return_in_progress', 'returned', 'cancelled', 'failed_delivery')
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE order_delivery_outcomes DROP CONSTRAINT order_delivery_outcomes_outcome_known;
            ALTER TABLE order_delivery_outcomes ADD CONSTRAINT order_delivery_outcomes_outcome_known CHECK (
                outcome IN ('shipped', 'in_transit', 'delivered', 'partially_delivered', 'delivery_charge_collected',
                            'return_in_progress', 'returned', 'cancelled', 'failed_delivery')
            );
        SQL);
    }
};
