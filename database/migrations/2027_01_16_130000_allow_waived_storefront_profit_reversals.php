<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A reversal still owed can be let go before it is taken (decided 2026-12-14,
 * Project Owner): exchanges settled before the original sale stood took back
 * profit they should not have, and what was only owed is waived, not credited.
 * A waived reversal moved no money, so it carries no wallet entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE partner_storefront_profit_reversals DROP CONSTRAINT partner_storefront_profit_reversals_status_known');
        DB::statement("ALTER TABLE partner_storefront_profit_reversals ADD CONSTRAINT partner_storefront_profit_reversals_status_known CHECK (status IN ('owed', 'posted', 'waived'))");
    }

    public function down(): void
    {
        DB::statement("UPDATE partner_storefront_profit_reversals SET status = 'owed' WHERE status = 'waived'");
        DB::statement('ALTER TABLE partner_storefront_profit_reversals DROP CONSTRAINT partner_storefront_profit_reversals_status_known');
        DB::statement("ALTER TABLE partner_storefront_profit_reversals ADD CONSTRAINT partner_storefront_profit_reversals_status_known CHECK (status IN ('owed', 'posted'))");
    }
};
