<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every order line given to a vendor is a purchase request it accepts or
 * rejects, then prepares, hands over and has checked by Banij (D131, release 2).
 *
 * - A commitment names its order line (`order_item_id`) so a line checkout gave
 *   a vendor carries one too, with no staff allocation behind it; a staff
 *   allocation's commitment keeps its allocation as well.
 * - New steps after Ready: Handed over (the vendor), Under verification (Banij
 *   collected it), Approved or Rejected (Banij checked it), Completed.
 * - Pickup instructions staff give the vendor, and when it was handed over and
 *   collected.
 * - `supplier_goods_receipts`: what Banij received, approved and rejected, once
 *   per commitment, immutable once written.
 * - A `handed_over` vendor stock movement: units leave the vendor for Banij.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER supplier_fulfilment_commitments_locked_columns ON supplier_fulfilment_commitments;
            ALTER TABLE supplier_fulfilment_commitments ALTER COLUMN order_item_allocation_id DROP NOT NULL;
        SQL);

        Schema::table('supplier_fulfilment_commitments', function (Blueprint $table) {
            $table->foreignId('order_item_id')->nullable()->after('order_item_allocation_id')->constrained()->restrictOnDelete();
            $table->text('pickup_instructions')->nullable()->after('quantity');
            $table->timestamp('handed_over_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->foreignId('collected_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('completed_at')->nullable();
        });

        DB::unprepared(<<<'SQL'
            UPDATE supplier_fulfilment_commitments c
               SET order_item_id = a.order_item_id
              FROM order_item_allocations a
             WHERE a.id = c.order_item_allocation_id AND c.order_item_id IS NULL;

            ALTER TABLE supplier_fulfilment_commitments ALTER COLUMN order_item_id SET NOT NULL;

            CREATE TRIGGER supplier_fulfilment_commitments_locked_columns
                BEFORE UPDATE OF public_id, reference, order_item_allocation_id, order_item_id, supplier_offer_id, quantity
                ON supplier_fulfilment_commitments
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'order_item_allocation_id', 'order_item_id', 'supplier_offer_id', 'quantity'
                );

            ALTER TABLE supplier_fulfilment_commitments
                DROP CONSTRAINT supplier_fulfilment_commitments_status_known;

            ALTER TABLE supplier_fulfilment_commitments
                ADD CONSTRAINT supplier_fulfilment_commitments_status_known CHECK (
                    status IN (
                        'awaiting_confirmation', 'confirmed', 'preparing', 'ready', 'handed_over',
                        'under_verification', 'approved', 'rejected', 'completed', 'failed', 'cancelled'
                    )
                ),
                ADD CONSTRAINT supplier_fulfilment_commitments_handover_is_recorded CHECK (
                    status NOT IN ('handed_over', 'under_verification', 'approved', 'rejected', 'completed')
                    OR handed_over_at IS NOT NULL OR collected_at IS NOT NULL
                );

            -- One live commitment per line checkout gave a vendor; a staff
            -- allocation already has one per allocation.
            CREATE UNIQUE INDEX supplier_fulfilment_commitments_one_live_checkout_line
                ON supplier_fulfilment_commitments (order_item_id)
                WHERE order_item_allocation_id IS NULL AND status NOT IN ('failed', 'cancelled');

            ALTER TABLE supplier_stock_movements
                DROP CONSTRAINT supplier_stock_movements_source_known;

            ALTER TABLE supplier_stock_movements
                ADD CONSTRAINT supplier_stock_movements_source_known CHECK (
                    source IN (
                        'initial', 'supplier_update_approved', 'staff_adjustment',
                        'reservation', 'reservation_committed', 'reservation_released',
                        'reservation_expired', 'delivered', 'return_received',
                        'supplier_update', 'handed_over'
                    )
                );
        SQL);

        Schema::create('supplier_goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('supplier_fulfilment_commitment_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();

            $table->unsignedInteger('received_quantity');
            $table->unsignedInteger('approved_quantity');
            $table->unsignedInteger('rejected_quantity');
            $table->string('condition', 16);
            $table->text('note')->nullable();

            $table->foreignId('decided_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('decided_at');
            $table->timestamps();

            $table->index(['supplier_id', 'decided_at']);
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_goods_receipts
                ADD CONSTRAINT supplier_goods_receipts_quantities_add_up CHECK (
                    approved_quantity + rejected_quantity = received_quantity
                ),
                ADD CONSTRAINT supplier_goods_receipts_condition_known CHECK (
                    condition IN ('good', 'damaged', 'mixed', 'not_received')
                );

            CREATE OR REPLACE FUNCTION feriwala_supplier_goods_receipt_is_final() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'a goods receipt is final: a correction is a supplier return or an adjustment'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER supplier_goods_receipts_are_final
                BEFORE UPDATE OR DELETE ON supplier_goods_receipts
                FOR EACH ROW EXECUTE FUNCTION feriwala_supplier_goods_receipt_is_final();
        SQL);
    }

    public function down(): void
    {
        Schema::dropIfExists('supplier_goods_receipts');
        DB::unprepared('DROP FUNCTION IF EXISTS feriwala_supplier_goods_receipt_is_final()');

        DB::unprepared(<<<'SQL'
            DROP INDEX IF EXISTS supplier_fulfilment_commitments_one_live_checkout_line;

            ALTER TABLE supplier_fulfilment_commitments
                DROP CONSTRAINT supplier_fulfilment_commitments_handover_is_recorded,
                DROP CONSTRAINT supplier_fulfilment_commitments_status_known;

            ALTER TABLE supplier_fulfilment_commitments
                ADD CONSTRAINT supplier_fulfilment_commitments_status_known CHECK (
                    status IN ('awaiting_confirmation', 'confirmed', 'preparing', 'ready', 'failed', 'cancelled')
                );

            ALTER TABLE supplier_stock_movements
                DROP CONSTRAINT supplier_stock_movements_source_known;

            ALTER TABLE supplier_stock_movements
                ADD CONSTRAINT supplier_stock_movements_source_known CHECK (
                    source IN (
                        'initial', 'supplier_update_approved', 'staff_adjustment',
                        'reservation', 'reservation_committed', 'reservation_released',
                        'reservation_expired', 'delivered', 'return_received',
                        'supplier_update'
                    )
                );

            DROP TRIGGER supplier_fulfilment_commitments_locked_columns ON supplier_fulfilment_commitments;

            CREATE TRIGGER supplier_fulfilment_commitments_locked_columns
                BEFORE UPDATE OF public_id, reference, order_item_allocation_id, supplier_offer_id, quantity
                ON supplier_fulfilment_commitments
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'order_item_allocation_id', 'supplier_offer_id', 'quantity'
                );
        SQL);

        Schema::table('supplier_fulfilment_commitments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('collected_by');
            $table->dropConstrainedForeignId('order_item_id');
            $table->dropColumn(['pickup_instructions', 'handed_over_at', 'collected_at', 'completed_at']);
        });
    }
};
