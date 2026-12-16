<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * When staff pick the Banij warehouse a wholesale line comes from, its stock is
 * set aside there instead of where it was first held, under a new reference
 * linked to the line as any second hold is (2026-12-17). Its own purpose, so each
 * kind stays apart.
 *
 * Additive: the constraint only gains a value.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE order_hold_reservations DROP CONSTRAINT IF EXISTS order_hold_reservations_purpose_known');
        DB::statement("ALTER TABLE order_hold_reservations ADD CONSTRAINT order_hold_reservations_purpose_known CHECK (purpose IN ('recovery', 'reinstated', 'payment_held', 'source_picked'))");
    }

    public function down(): void
    {
        // A row of the new purpose keeps its value; the wider constraint stays.
    }
};
