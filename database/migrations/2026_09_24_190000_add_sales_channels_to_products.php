<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Partner Selling and wholesale, switched on per product (§11.1, §11.2).
 *
 * Two columns rather than two booleans, holding §11.2's own channel statuses —
 * "Partner Selling Enabled", "Wholesale Disabled" — so the vocabulary of the
 * specification is what is stored, and each column's CHECK admits only its own
 * two values.
 *
 * **Both start disabled.** A product is offered on a channel because somebody
 * decided it should be, never because the column defaulted that way; §12 names
 * "be enabled for Partner Selling" as a condition, not an assumption.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('partner_selling_status', 30)->default('partner_selling_disabled')->after('account_scope');
            $table->string('wholesale_status', 30)->default('wholesale_disabled')->after('partner_selling_status');

            $table->index(['status', 'partner_selling_status']);
            $table->index(['status', 'wholesale_status']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE products
                ADD CONSTRAINT products_partner_selling_status_known
                    CHECK (partner_selling_status IN ('partner_selling_enabled', 'partner_selling_disabled')),
                ADD CONSTRAINT products_wholesale_status_known
                    CHECK (wholesale_status IN ('wholesale_enabled', 'wholesale_disabled'));
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE products
                DROP CONSTRAINT IF EXISTS products_partner_selling_status_known,
                DROP CONSTRAINT IF EXISTS products_wholesale_status_known;
        SQL);

        Schema::table('products', function (Blueprint $table) {
            $table->dropIndex(['status', 'partner_selling_status']);
            $table->dropIndex(['status', 'wholesale_status']);
            $table->dropColumn(['partner_selling_status', 'wholesale_status']);
        });
    }
};
