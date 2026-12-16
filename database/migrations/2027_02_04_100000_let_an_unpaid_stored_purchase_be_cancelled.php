<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A purchase kept at Banij Warehouse whose payment came to nothing (before D34) may
 * end Cancelled: going by way of Refund pending said it was refunded (D75).
 *
 * Additive: no order is changed here.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('order_status_transitions')->insertOrIgnore([
            'from_status' => 'stored',
            'to_status' => 'cancelled',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The map is append-only (its system rows are fixed by trigger), and an unused row does no harm.
    }
};
