<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Formula 4 (2026-12-14): the Partner's own units are never charged their
 * purchase cost again; only service charges come off. A profit already
 * credited keeps the formula it was credited under.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2, 3, 4))');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_formula_known');
        DB::statement('ALTER TABLE partner_storefront_profits ADD CONSTRAINT partner_storefront_profits_formula_known CHECK (formula_version IN (1, 2, 3))');
    }
};
