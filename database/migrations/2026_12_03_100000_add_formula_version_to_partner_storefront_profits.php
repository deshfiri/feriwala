<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The Partner profit formula a profit was worked out under (D40).
 *
 *   1 — final selling price − wholesale price − delivery charge − tax − Banij fees
 *       (the delivery the customer paid covers delivery; no cash-on-delivery charge).
 *   2 — the same, less a 1% cash-on-delivery charge on a cash-on-delivery order,
 *       taken on the customer collection: the product selling price plus the
 *       delivery charge (owner's rule of 2026-12-03). Never on an order paid online.
 *
 * Every existing row is version 1. A profit not yet credited is worked out again
 * under the current version before it can release; a profit already credited
 * keeps the version it was credited under, so a later recalculation (a return,
 * say) never takes back the charge it was not credited under.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_storefront_profits', function (Blueprint $table) {
            $table->unsignedSmallInteger('formula_version')->default(1)->after('profit_amount');
        });

        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');

        Schema::table('partner_storefront_profits', function (Blueprint $table) {
            $table->dropColumn('formula_version');
        });
    }
};
