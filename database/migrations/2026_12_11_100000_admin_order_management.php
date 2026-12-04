<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The admin order list's filters, and staff notes on an order (P6-7).
 *
 * The indexes are the ones the list's filters reach for: a courier, an exact
 * tracking number or consignment, an exact SKU, a district, a delivery zone.
 * Product names are matched as text over `order_items` once per query, which
 * no b-tree helps with; a trigram index would, and needs `pg_trgm`, which is a
 * separate decision.
 *
 * Notes are append-only, like the audit log they sit beside: a note that was
 * wrong is answered by another note, never rewritten.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->index(['delivery_district_id', 'placed_at'], 'orders_delivery_district_placed_at_index');
            $table->index(['delivery_area', 'placed_at'], 'orders_delivery_area_placed_at_index');
            $table->index('placed_at', 'orders_placed_at_index');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->index('courier_provider_id', 'shipments_courier_provider_id_index');
            $table->index('tracking_number', 'shipments_tracking_number_index');
            $table->index('external_id', 'shipments_external_id_index');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->index('sku', 'order_items_sku_index');
        });

        Schema::create('order_notes', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('author_id')->constrained('users')->restrictOnDelete();
            $table->text('body');
            $table->timestamp('created_at');

            $table->index(['order_id', 'created_at']);
        });

        DB::unprepared(<<<'SQL'
            CREATE OR REPLACE FUNCTION feriwala_order_note_is_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'an order note is never changed or deleted; add another note'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER order_notes_no_update
                BEFORE UPDATE ON order_notes
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_note_is_append_only();

            CREATE TRIGGER order_notes_no_delete
                BEFORE DELETE ON order_notes
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_note_is_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_notes_no_delete ON order_notes;
            DROP TRIGGER IF EXISTS order_notes_no_update ON order_notes;
            DROP FUNCTION IF EXISTS feriwala_order_note_is_append_only();
        SQL);

        Schema::dropIfExists('order_notes');

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropIndex('order_items_sku_index');
        });

        Schema::table('shipments', function (Blueprint $table) {
            $table->dropIndex('shipments_external_id_index');
            $table->dropIndex('shipments_tracking_number_index');
            $table->dropIndex('shipments_courier_provider_id_index');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex('orders_placed_at_index');
            $table->dropIndex('orders_delivery_area_placed_at_index');
            $table->dropIndex('orders_delivery_district_placed_at_index');
        });
    }
};
