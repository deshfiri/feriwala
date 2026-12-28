<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Money that arrives after its order was cancelled goes back by itself (D146): the
 * order may go from Cancelled to Refund pending, and a payment says since when its
 * money is waiting to be put where it belongs.
 *
 * Additive: no order or payment is changed here. One that arrived late before this
 * carries no such date, so no sweep pays it out: staff may have dealt with it already.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payments', function (Blueprint $table) {
            $table->timestamp('late_money_waiting_at')->nullable()->after('reconciliation_required_at');
        });

        // Only the few still waiting are ever looked for.
        DB::statement('CREATE INDEX payments_late_money_waiting_index ON payments (late_money_waiting_at) WHERE late_money_waiting_at IS NOT NULL');

        DB::table('order_status_transitions')->insertOrIgnore([
            'from_status' => 'cancelled',
            'to_status' => 'refund_pending',
            'is_system' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        // The map is append-only (its system rows are fixed by trigger), and an unused row does no harm.
        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_late_money_waiting_index');
            $table->dropColumn('late_money_waiting_at');
        });
    }
};
