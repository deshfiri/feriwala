<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banij's own coupons come back for the package payment (Project Owner,
 * 2026-12-23; D118). A fixed coupon's amount was the one value D24 left in
 * poisha; it is flat Taka from now on, in its own column, like every other
 * amount. `value` keeps only a percentage, in basis points.
 *
 * Existing fixed coupons are carried over once, here: their poisha become
 * Taka. Nothing in the application divides by 100 again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->decimal('amount', 19, 2)->nullable()->after('value');
        });

        DB::statement("UPDATE coupons SET amount = value::numeric / 100 WHERE discount_type = 'fixed'");
    }

    public function down(): void
    {
        Schema::table('coupons', function (Blueprint $table) {
            $table->dropColumn('amount');
        });
    }
};
