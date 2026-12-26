<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Banij orders stock from a vendor for its own warehouse, with no customer
 * order behind it (D131, release 3).
 *
 * - A vendor order (`supplier_fulfilment_commitments`) is now either for an
 *   order line or a stock order: a stock order names the warehouse the goods
 *   go into and who asked for it, and no order line.
 * - Its payable names the stock order and no order or order line, is raised as
 *   `stock_order`, and is always paid on Banij's approval of the goods.
 * - The units Banij approves arrive in that warehouse: the check records the
 *   warehouse movement (`supplier_goods_receipts.stock_movement_id`).
 * - Vendor units held for a stock order move as `stock_order_held` and
 *   `stock_order_released`.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared('ALTER TABLE supplier_fulfilment_commitments ALTER COLUMN order_item_id DROP NOT NULL;');

        Schema::table('supplier_fulfilment_commitments', function (Blueprint $table) {
            $table->foreignId('warehouse_id')->nullable()->after('order_item_id')->constrained()->restrictOnDelete();
            $table->foreignId('requested_by')->nullable()->after('warehouse_id')->constrained('users')->restrictOnDelete();
        });

        Schema::table('supplier_payables', function (Blueprint $table) {
            $table->foreignId('supplier_fulfilment_commitment_id')->nullable()->unique()->after('order_item_allocation_id')->constrained()->restrictOnDelete();
        });

        Schema::table('supplier_goods_receipts', function (Blueprint $table) {
            $table->foreignId('stock_movement_id')->nullable()->constrained()->restrictOnDelete();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_fulfilment_commitments
                ADD CONSTRAINT supplier_fulfilment_commitments_line_or_stock_order CHECK (
                    (order_item_id IS NULL) = (warehouse_id IS NOT NULL)
                    AND (order_item_id IS NOT NULL OR (order_item_allocation_id IS NULL AND requested_by IS NOT NULL))
                );

            ALTER TABLE supplier_payables ALTER COLUMN order_id DROP NOT NULL;
            ALTER TABLE supplier_payables ALTER COLUMN order_item_id DROP NOT NULL;

            ALTER TABLE supplier_payables
                DROP CONSTRAINT supplier_payables_event_known,
                DROP CONSTRAINT supplier_payables_allocation_matches_event;

            ALTER TABLE supplier_payables
                ADD CONSTRAINT supplier_payables_event_known CHECK (
                    triggering_event IN ('order_placed', 'staff_allocation', 'reallocation', 'stock_order')
                ),
                ADD CONSTRAINT supplier_payables_allocation_matches_event CHECK (
                    (triggering_event = 'order_placed' AND order_item_allocation_id IS NULL AND order_item_id IS NOT NULL)
                    OR (triggering_event IN ('staff_allocation', 'reallocation') AND order_item_allocation_id IS NOT NULL)
                    OR (
                        triggering_event = 'stock_order'
                        AND order_item_allocation_id IS NULL AND order_item_id IS NULL AND order_id IS NULL
                        AND supplier_fulfilment_commitment_id IS NOT NULL AND earning_rule = 'goods_approval'
                    )
                ),
                ADD CONSTRAINT supplier_payables_order_or_stock_order CHECK (
                    (order_item_id IS NULL) = (supplier_fulfilment_commitment_id IS NOT NULL)
                    AND (order_item_id IS NULL) = (order_id IS NULL)
                );

            CREATE OR REPLACE FUNCTION feriwala_supplier_payable_matches_line() RETURNS trigger AS $$
            BEGIN
                IF NEW.supplier_fulfilment_commitment_id IS NOT NULL THEN
                    IF NOT EXISTS (
                        SELECT 1
                        FROM supplier_fulfilment_commitments c
                        JOIN supplier_offers o ON o.id = c.supplier_offer_id
                        JOIN supplier_offer_price_changes p ON p.id = NEW.supplier_offer_price_change_id
                        WHERE c.id = NEW.supplier_fulfilment_commitment_id
                          AND c.order_item_id IS NULL
                          AND c.supplier_offer_id = NEW.supplier_offer_id
                          AND c.quantity = NEW.quantity
                          AND o.supplier_id = NEW.supplier_id
                          AND p.supplier_offer_id = NEW.supplier_offer_id
                          AND p.supplier_rate = NEW.supplier_rate
                    ) THEN
                        RAISE EXCEPTION 'a stock order payable must match its stock order and the offer''s rate'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF NEW.order_item_allocation_id IS NOT NULL THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM order_item_allocations
                        WHERE id = NEW.order_item_allocation_id
                          AND order_id = NEW.order_id
                          AND order_item_id = NEW.order_item_id
                          AND source_type = 'supplier_offer'
                          AND supplier_id = NEW.supplier_id
                          AND supplier_offer_id = NEW.supplier_offer_id
                          AND supplier_offer_price_change_id = NEW.supplier_offer_price_change_id
                          AND quantity = NEW.quantity
                          AND unit_cost = NEW.supplier_rate
                          AND currency_code = NEW.currency_code
                    ) THEN
                        RAISE EXCEPTION 'a Supplier payable must match the allocation it was raised for'
                            USING ERRCODE = 'integrity_constraint_violation';
                    END IF;

                    RETURN NEW;
                END IF;

                IF NOT EXISTS (
                    SELECT 1 FROM order_items
                    WHERE id = NEW.order_item_id
                      AND order_id = NEW.order_id
                      AND supplier_id = NEW.supplier_id
                      AND supplier_offer_id = NEW.supplier_offer_id
                      AND supplier_offer_price_change_id = NEW.supplier_offer_price_change_id
                      AND supplier_allocated_quantity = NEW.quantity
                      AND supplier_rate = NEW.supplier_rate
                      AND supplier_currency_code = NEW.currency_code
                ) THEN
                    RAISE EXCEPTION 'a Supplier payable must match the allocation snapshot of its order line'
                        USING ERRCODE = 'integrity_constraint_violation';
                END IF;

                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql;

            DROP TRIGGER supplier_payables_locked_columns ON supplier_payables;

            CREATE TRIGGER supplier_payables_locked_columns
                BEFORE UPDATE OF public_id, reference, supplier_id, order_id, order_item_id, supplier_offer_id,
                    supplier_offer_price_change_id, quantity, supplier_rate, gross_amount, currency_code,
                    triggering_event, earning_rule, idempotency_key, supplier_fulfilment_commitment_id
                ON supplier_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'supplier_id', 'order_id', 'order_item_id', 'supplier_offer_id',
                    'supplier_offer_price_change_id', 'quantity', 'supplier_rate', 'gross_amount', 'currency_code',
                    'triggering_event', 'earning_rule', 'idempotency_key', 'supplier_fulfilment_commitment_id'
                );

            ALTER TABLE supplier_stock_movements
                DROP CONSTRAINT supplier_stock_movements_source_known;

            ALTER TABLE supplier_stock_movements
                ADD CONSTRAINT supplier_stock_movements_source_known CHECK (
                    source IN (
                        'initial', 'supplier_update_approved', 'staff_adjustment',
                        'reservation', 'reservation_committed', 'reservation_released',
                        'reservation_expired', 'delivered', 'return_received',
                        'supplier_update', 'handed_over', 'stock_order_held', 'stock_order_released'
                    )
                );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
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

            DROP TRIGGER supplier_payables_locked_columns ON supplier_payables;

            CREATE TRIGGER supplier_payables_locked_columns
                BEFORE UPDATE OF public_id, reference, supplier_id, order_id, order_item_id, supplier_offer_id,
                    supplier_offer_price_change_id, quantity, supplier_rate, gross_amount, currency_code,
                    triggering_event, earning_rule, idempotency_key
                ON supplier_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked(
                    'public_id', 'reference', 'supplier_id', 'order_id', 'order_item_id', 'supplier_offer_id',
                    'supplier_offer_price_change_id', 'quantity', 'supplier_rate', 'gross_amount', 'currency_code',
                    'triggering_event', 'earning_rule', 'idempotency_key'
                );

            ALTER TABLE supplier_payables
                DROP CONSTRAINT supplier_payables_order_or_stock_order,
                DROP CONSTRAINT supplier_payables_allocation_matches_event,
                DROP CONSTRAINT supplier_payables_event_known;

            ALTER TABLE supplier_payables
                ADD CONSTRAINT supplier_payables_event_known CHECK (
                    triggering_event IN ('order_placed', 'staff_allocation', 'reallocation')
                ),
                ADD CONSTRAINT supplier_payables_allocation_matches_event CHECK (
                    (triggering_event = 'order_placed' AND order_item_allocation_id IS NULL)
                    OR (triggering_event IN ('staff_allocation', 'reallocation') AND order_item_allocation_id IS NOT NULL)
                );

            ALTER TABLE supplier_fulfilment_commitments
                DROP CONSTRAINT supplier_fulfilment_commitments_line_or_stock_order;
        SQL);

        Schema::table('supplier_goods_receipts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_movement_id');
        });

        Schema::table('supplier_payables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('supplier_fulfilment_commitment_id');
        });

        Schema::table('supplier_fulfilment_commitments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('requested_by');
            $table->dropConstrainedForeignId('warehouse_id');
        });
    }
};
