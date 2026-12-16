<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The wholesale unit price in force while a sale's 24 hours ran, kept on each
 * profit line (D72). A sale below its wholesale price is judged on this one: a
 * price raised after the hold ended never makes a Partner owe for a sale that
 * covered its cost when it counted. Empty for lines last worked out before this.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_storefront_profit_lines', function (Blueprint $table): void {
            $table->decimal('hold_end_unit_price', 19, 2)->nullable()->after('wholesale_unit_price');
        });
    }

    public function down(): void
    {
        Schema::table('partner_storefront_profit_lines', function (Blueprint $table): void {
            $table->dropColumn('hold_end_unit_price');
        });
    }
};
