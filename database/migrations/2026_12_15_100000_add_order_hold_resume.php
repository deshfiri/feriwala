<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A manual hold that goes back to the step it stopped (D50).
 *
 * `hold_resume` remembers where a held order was — which track and which
 * value — so releasing it returns it there and not to a guess. And the order's
 * own status map gains the ways back it did not have: a Storefront order held
 * while verifying the customer, picking, packing, packed or booked goes back to
 * exactly that.
 *
 * Additive: no status is removed, no order rewritten.
 */
return new class extends Migration
{
    private const MOVES = [
        'on_hold' => ['customer_verification_pending', 'picking', 'packing', 'ready_for_pickup', 'courier_assigned'],
    ];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->json('hold_resume')->nullable();
        });

        $now = now();

        foreach (self::MOVES as $from => $targets) {
            foreach ($targets as $to) {
                DB::table('order_status_transitions')->insertOrIgnore([
                    'from_status' => $from,
                    'to_status' => $to,
                    'is_system' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('hold_resume');
        });

        // System transitions are fixed by trigger and are never removed.
    }
};
