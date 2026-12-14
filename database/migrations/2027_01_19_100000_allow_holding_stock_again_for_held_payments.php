<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A paid wholesale order held because its stock could not be committed at
 * payment (P4-10) goes on when staff let it, with its stock set aside again
 * under a new reference, linked to the line as a lapsed hold already is
 * (2026-12-15). Its own purpose, so each kind of second hold stays apart.
 *
 * Additive: the constraint only gains a value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE order_hold_reservations DROP CONSTRAINT IF EXISTS order_hold_reservations_purpose_known');
        DB::statement("ALTER TABLE order_hold_reservations ADD CONSTRAINT order_hold_reservations_purpose_known CHECK (purpose IN ('recovery', 'reinstated', 'payment_held'))");
    }

    public function down(): void
    {
        // A row of the new purpose keeps its value; the wider constraint stays.
    }
};
