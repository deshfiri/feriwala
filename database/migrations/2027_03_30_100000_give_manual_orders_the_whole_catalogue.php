<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Manual orders without a storefront, from the whole catalogue (D144).
 *
 *   - `websites.is_manual_channel`: the one row per business its manual orders
 *     go through when it has no storefront, under the business's own name. An
 *     order, its customer and its payment all belong to a store, so it is a row
 *     here; it is not a website, has no address, and is left out of every list
 *     and count of websites.
 *   - `orders.placed_manually`: the Partner took the order for their customer.
 *     Marked once at placement and locked. Such an order may hold any product
 *     the Partner is eligible to sell, published on a storefront or not.
 *
 * Orders already taken by hand are marked from what recorded them: the audit
 * log, and fraud protection's assessment.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table): void {
            $table->boolean('is_manual_channel')->default(false);
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('placed_manually')->default(false);
        });

        DB::unprepared(<<<'SQL'
            CREATE UNIQUE INDEX websites_one_manual_channel_per_account
                ON websites (business_account_id) WHERE is_manual_channel;

            ALTER TABLE websites ADD CONSTRAINT websites_manual_channel_has_no_address
                CHECK (NOT is_manual_channel OR (domain IS NULL AND requested_address IS NULL));

            CREATE TRIGGER websites_is_manual_channel_locked
                BEFORE UPDATE OF is_manual_channel ON websites
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('is_manual_channel');

            UPDATE orders SET placed_manually = true
            WHERE source = 'website'
                AND (
                    id IN (
                        SELECT auditable_id FROM audit_logs
                        WHERE action = 'order.placed_on_behalf' AND auditable_id IS NOT NULL
                    )
                    OR id IN (SELECT order_id FROM order_risk_assessments WHERE is_manual)
                );

            UPDATE orders AS exchanged SET placed_manually = true
            FROM orders AS original
            WHERE exchanged.original_order_id = original.id
                AND exchanged.source = 'exchange'
                AND original.placed_manually;

            CREATE TRIGGER orders_placed_manually_locked
                BEFORE UPDATE OF placed_manually ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('placed_manually');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS orders_placed_manually_locked ON orders;
            DROP TRIGGER IF EXISTS websites_is_manual_channel_locked ON websites;
            ALTER TABLE websites DROP CONSTRAINT IF EXISTS websites_manual_channel_has_no_address;
            DROP INDEX IF EXISTS websites_one_manual_channel_per_account;
        SQL);

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('placed_manually');
        });

        Schema::table('websites', function (Blueprint $table): void {
            $table->dropColumn('is_manual_channel');
        });
    }
};
