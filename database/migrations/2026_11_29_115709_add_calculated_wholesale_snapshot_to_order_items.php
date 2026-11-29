<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The calculated wholesale price a Storefront line is settled on (D40,
 * wholesale-snapshot-v2).
 *
 *   - `order_items.calculated_wholesale_unit_price` — the Product's or Variant's
 *     calculated wholesale price per unit (fixed, or base cost + markup, at the
 *     quantity tier), frozen at placement. The history guard already refuses any
 *     change to an order line, so it is set once, at insert, and never again.
 *   - `order_item_wholesale_backfills` — for a line placed before the snapshot,
 *     the one reviewed figure finance records for it: append-only, one per line,
 *     with its reason and reference. Never inferred from today's catalogue.
 *   - Repair items may now record a pending profit recalculated before release.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->decimal('calculated_wholesale_unit_price', 19, 2)->nullable()->after('product_cost');
        });

        Schema::create('order_item_wholesale_backfills', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_item_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->char('currency_code', 3);
            $table->decimal('unit_price', 19, 2);
            $table->text('reason');
            $table->string('reference', 191);
            $table->timestamp('created_at');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_items
                ADD CONSTRAINT order_items_calculated_wholesale_not_negative
                    CHECK (calculated_wholesale_unit_price IS NULL OR calculated_wholesale_unit_price >= 0);

            ALTER TABLE order_item_wholesale_backfills
                ADD CONSTRAINT order_item_wholesale_backfills_unit_price_not_negative CHECK (unit_price >= 0);

            CREATE TRIGGER order_item_wholesale_backfills_no_update
                BEFORE UPDATE ON order_item_wholesale_backfills
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            CREATE TRIGGER order_item_wholesale_backfills_no_delete
                BEFORE DELETE ON order_item_wholesale_backfills
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            ALTER TABLE storefront_profit_repair_items
                DROP CONSTRAINT storefront_profit_repair_items_classification_known,
                ADD CONSTRAINT storefront_profit_repair_items_classification_known CHECK (
                    classification IN ('already_correct', 'over_credited', 'under_credited', 'pending_recalculated', 'unresolved', 'skipped', 'technical_failure')
                );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE storefront_profit_repair_items
                DROP CONSTRAINT storefront_profit_repair_items_classification_known,
                ADD CONSTRAINT storefront_profit_repair_items_classification_known CHECK (
                    classification IN ('already_correct', 'over_credited', 'under_credited', 'unresolved', 'skipped', 'technical_failure')
                );
        SQL);

        Schema::dropIfExists('order_item_wholesale_backfills');

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('calculated_wholesale_unit_price');
        });
    }
};
