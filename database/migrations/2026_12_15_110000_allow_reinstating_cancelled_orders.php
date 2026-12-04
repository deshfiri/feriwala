<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff may take back the cancellation of an order nobody paid for, and the
 * order goes back to the step it was cancelled at (Project Owner, 2026-12-04).
 *
 * - The order's status map gains the way back from Cancelled to every step an
 *   unpaid order can be cancelled at — never to Paid, Shipped or later.
 * - The stock a line held was released and is never revived; the line cannot
 *   be repointed, so stock is set aside again under a new reference and linked
 *   to the line, as a lapsed hold already is (D36) — with no receivable
 *   collection behind it, and its own purpose.
 *
 * Additive: nothing is removed, and no order, reservation or payment is
 * rewritten here.
 */
return new class extends Migration
{
    private const BACK_FROM_CANCELLED = [
        'new', 'pending_confirmation', 'customer_verification_pending', 'confirmed', 'payment_pending',
        'processing', 'stock_reserved', 'ready_for_fulfillment', 'picking', 'packing', 'ready_for_pickup',
        'courier_assigned', 'on_hold',
    ];

    public function up(): void
    {
        $now = now();

        foreach (self::BACK_FROM_CANCELLED as $to) {
            DB::table('order_status_transitions')->insertOrIgnore([
                'from_status' => 'cancelled',
                'to_status' => $to,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        DB::statement('ALTER TABLE order_hold_reservations ALTER COLUMN order_receivable_collection_id DROP NOT NULL');
        DB::statement('ALTER TABLE order_hold_reservations DROP CONSTRAINT IF EXISTS order_hold_reservations_purpose_known');
        DB::statement("ALTER TABLE order_hold_reservations ADD CONSTRAINT order_hold_reservations_purpose_known CHECK (purpose IN ('recovery', 'reinstated'))");
    }

    public function down(): void
    {
        // System transitions are fixed by trigger and are never removed; a
        // reinstated hold keeps its row, so the column stays optional.
    }
};
