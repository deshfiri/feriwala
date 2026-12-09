<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Profit formula version 3 (D54): version 2, less the payment gateway fee on an
 * order paid online whose Partner carries that fee. A profit already credited
 * keeps the version it was credited under.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2, 3))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2))');
    }
};
