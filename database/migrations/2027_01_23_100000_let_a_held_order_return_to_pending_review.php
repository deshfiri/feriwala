<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * An order held before anybody worked on it goes back to exactly there (D50).
 *
 * A wholesale order waits at Pending review until Banij starts on it, and may be
 * held there; the way back was missing, so releasing such a hold always failed
 * (found 2026-12-16).
 *
 * Additive: no status is removed, no order rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('order_fulfillment_status_transitions')->insertOrIgnore([
            'from_status' => 'on_hold',
            'to_status' => 'pending_review',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // System transitions are fixed by trigger and are never removed.
    }
};
