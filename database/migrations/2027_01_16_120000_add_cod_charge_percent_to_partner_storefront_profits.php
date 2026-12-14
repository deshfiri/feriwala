<?php

use App\Domain\Order\CodFeeRate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The COD fee rate a Storefront profit was worked out at (owner's decision of
 * 2026-12-14). The Partner's cash-on-delivery charge was a fixed 1%; it is now
 * the COD fee set in Admin → Delivery settings ({@see CodFeeRate}).
 *
 * Written each time a profit not yet credited is worked out, like
 * `formula_version`, so it holds the rate the profit was credited at; once the
 * profit is credited it never changes, and a later change of the setting never
 * rewrites what a Partner was paid. Every profit already settled was credited
 * at 1% and says so; one still open takes the setting when it is next worked
 * out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('partner_storefront_profits', function (Blueprint $table) {
            $table->decimal('cod_charge_percent', 5, 2)->nullable()->after('formula_version');
        });

        DB::table('partner_storefront_profits')
            ->whereIn('status', ['released', 'reversed', 'cancelled'])
            ->update(['cod_charge_percent' => '1.00']);

        DB::unprepared(<<<'SQL'
            ALTER TABLE partner_storefront_profits
                ADD CONSTRAINT partner_storefront_profits_cod_charge_percent_range CHECK (
                    cod_charge_percent IS NULL OR (cod_charge_percent >= 0 AND cod_charge_percent <= 100)
                );

            CREATE TRIGGER partner_storefront_profits_cod_rate_locked
                BEFORE UPDATE OF cod_charge_percent ON partner_storefront_profits
                FOR EACH ROW WHEN (OLD.wallet_transaction_id IS NOT NULL)
                EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('cod_charge_percent');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS partner_storefront_profits_cod_rate_locked ON partner_storefront_profits;
            ALTER TABLE partner_storefront_profits DROP CONSTRAINT IF EXISTS partner_storefront_profits_cod_charge_percent_range;
        SQL);

        Schema::table('partner_storefront_profits', function (Blueprint $table) {
            $table->dropColumn('cod_charge_percent');
        });
    }
};
