<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Formula 5 (D140): the Platform fee, on the products the customer kept, instead
 * of the COD fee, which was taken on the delivery charge as well. Only for an
 * order under the Platform fee; one paid before there was one keeps formula 4.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2, 3, 4, 5))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2, 3, 4))');
    }
};
