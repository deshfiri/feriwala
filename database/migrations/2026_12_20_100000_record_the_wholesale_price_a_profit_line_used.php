<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A Storefront profit follows the product's current calculated wholesale price
 * until it is credited (owner's decision of 2026-12-05): a price raised or cut
 * after the order was placed changes what the Partner earns, up to the moment
 * the profit is paid. Each line keeps the unit price it was worked out on, and
 * once the profit is credited that is the price it stays on — a later change
 * to the product never reaches money already paid.
 *
 * Null for a line from the Partner's own stock, and for lines credited before
 * this column existed (they stay on the price they were credited on).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_storefront_profit_lines', function (Blueprint $table) {
            $table->decimal('wholesale_unit_price', 19, 2)->nullable()->after('cost_amount');
        });
    }

    public function down(): void
    {
        Schema::table('partner_storefront_profit_lines', function (Blueprint $table) {
            $table->dropColumn('wholesale_unit_price');
        });
    }
};
