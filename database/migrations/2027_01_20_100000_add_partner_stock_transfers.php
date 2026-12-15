<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Moving a Partner's stored units from one Banij warehouse to another.
 *
 * A lot's warehouse is set once, so units never move by editing a lot. A move
 * takes the units out of their lots in the first warehouse — exactly as a sale
 * would, at exactly what they cost — and each slice becomes a lot of its own in
 * the second, with the same cost and purchase date, naming the lot it came from
 * and the purchase lot it began in. The Partner's own figures are not touched:
 * their total never changes, and they never see a warehouse.
 *
 * `partner_stock_transfers` is the record of each move (who, from where, to
 * where, how many, why); its lot movements, `moved_out` and `moved_in`, are the
 * new history entries and must name it. Both are append-only.
 */
return new class extends Migration
{
    /** The lot columns frozen when lots were created. */
    private const LOT_LOCKED = [
        'public_id', 'business_account_id', 'partner_stock_item_id', 'product_id', 'product_variant_id',
        'source_order_id', 'source_order_item_id', 'provenance', 'purchased_quantity', 'currency_code',
        'net_cost', 'unit_cost', 'cost_is_known', 'purchased_at', 'created_at',
    ];

    /** And the two this migration adds, frozen the same way. */
    private const LOT_LOCKED_NOW = [...self::LOT_LOCKED, 'transferred_from_lot_id', 'origin_lot_id'];

    public function up(): void
    {
        Schema::create('partner_stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->ulid('public_id')->unique();
            $table->foreignId('business_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('partner_stock_item_id')->constrained('partner_stock_items')->restrictOnDelete();
            $table->foreignId('from_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->foreignId('to_warehouse_id')->constrained('warehouses')->restrictOnDelete();
            $table->integer('quantity');
            $table->text('reason');
            $table->foreignId('actor_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('created_at');

            $table->index(['partner_stock_item_id', 'id']);
        });

        Schema::table('partner_stock_cost_lots', function (Blueprint $table) {
            // A moved lot: the lot its units left, and the lot they first came
            // into the Partner's stock in. Null on every other lot.
            $table->foreignId('transferred_from_lot_id')->nullable()->constrained('partner_stock_cost_lots')->restrictOnDelete();
            $table->foreignId('origin_lot_id')->nullable()->constrained('partner_stock_cost_lots')->restrictOnDelete();

            $table->index('origin_lot_id');
        });

        Schema::table('partner_stock_lot_movements', function (Blueprint $table) {
            $table->foreignId('partner_stock_transfer_id')->nullable()->constrained('partner_stock_transfers')->restrictOnDelete();
        });

        DB::unprepared(<<<SQL
            ALTER TABLE partner_stock_transfers
                ADD CONSTRAINT partner_stock_transfers_moves_something CHECK (quantity > 0),
                ADD CONSTRAINT partner_stock_transfers_two_warehouses CHECK (from_warehouse_id <> to_warehouse_id);

            CREATE TRIGGER partner_stock_transfers_no_update
                BEFORE UPDATE ON partner_stock_transfers
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            CREATE TRIGGER partner_stock_transfers_no_delete
                BEFORE DELETE ON partner_stock_transfers
                FOR EACH ROW EXECUTE FUNCTION feriwala_table_is_append_only();

            ALTER TABLE partner_stock_cost_lots
                DROP CONSTRAINT partner_stock_cost_lots_provenance_known,
                ADD CONSTRAINT partner_stock_cost_lots_provenance_known CHECK (
                    provenance IN ('purchase', 'opening', 'adjustment', 'transfer')
                ),
                ADD CONSTRAINT partner_stock_cost_lots_transfer_names_its_lots CHECK (
                    (provenance = 'transfer') = (transferred_from_lot_id IS NOT NULL)
                    AND (transferred_from_lot_id IS NULL) = (origin_lot_id IS NULL)
                ),
                ADD CONSTRAINT partner_stock_cost_lots_transfer_has_warehouse CHECK (
                    provenance <> 'transfer' OR (warehouse_id IS NOT NULL AND warehouse_evidence = 'stock_transfer')
                ),
                DROP CONSTRAINT partner_stock_cost_lots_warehouse_evidence_known,
                ADD CONSTRAINT partner_stock_cost_lots_warehouse_evidence_known CHECK (
                    warehouse_evidence IS NULL
                    OR warehouse_evidence IN ('wholesale_allocation', 'wholesale_reservation', 'stock_history', 'return_receipt', 'stock_transfer')
                );

            DROP TRIGGER partner_stock_cost_lots_locked_columns ON partner_stock_cost_lots;

            CREATE TRIGGER partner_stock_cost_lots_locked_columns
                BEFORE UPDATE OF {$this->columns(self::LOT_LOCKED_NOW)} ON partner_stock_cost_lots
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked({$this->arguments(self::LOT_LOCKED_NOW)});

            ALTER TABLE partner_stock_lot_movements
                DROP CONSTRAINT partner_stock_lot_movements_type_known,
                ADD CONSTRAINT partner_stock_lot_movements_type_known CHECK (
                    type IN ('received', 'allocated', 'released', 'returned', 'reversed', 'adjusted', 'moved_out', 'moved_in')
                ),
                DROP CONSTRAINT partner_stock_lot_movements_sign_matches_type,
                ADD CONSTRAINT partner_stock_lot_movements_sign_matches_type CHECK (
                    (type IN ('received', 'released', 'returned', 'moved_in') AND quantity > 0)
                    OR (type IN ('allocated', 'reversed', 'moved_out') AND quantity < 0)
                    OR type = 'adjusted'
                ),
                ADD CONSTRAINT partner_stock_lot_movements_move_names_transfer CHECK (
                    (type IN ('moved_out', 'moved_in')) = (partner_stock_transfer_id IS NOT NULL)
                );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<SQL
            ALTER TABLE partner_stock_lot_movements
                DROP CONSTRAINT partner_stock_lot_movements_move_names_transfer,
                DROP CONSTRAINT partner_stock_lot_movements_sign_matches_type,
                ADD CONSTRAINT partner_stock_lot_movements_sign_matches_type CHECK (
                    (type IN ('received', 'released', 'returned') AND quantity > 0)
                    OR (type IN ('allocated', 'reversed') AND quantity < 0)
                    OR type = 'adjusted'
                ),
                DROP CONSTRAINT partner_stock_lot_movements_type_known,
                ADD CONSTRAINT partner_stock_lot_movements_type_known CHECK (
                    type IN ('received', 'allocated', 'released', 'returned', 'reversed', 'adjusted')
                );

            DROP TRIGGER partner_stock_cost_lots_locked_columns ON partner_stock_cost_lots;

            CREATE TRIGGER partner_stock_cost_lots_locked_columns
                BEFORE UPDATE OF {$this->columns(self::LOT_LOCKED)} ON partner_stock_cost_lots
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked({$this->arguments(self::LOT_LOCKED)});

            ALTER TABLE partner_stock_cost_lots
                DROP CONSTRAINT partner_stock_cost_lots_warehouse_evidence_known,
                ADD CONSTRAINT partner_stock_cost_lots_warehouse_evidence_known CHECK (
                    warehouse_evidence IS NULL
                    OR warehouse_evidence IN ('wholesale_allocation', 'wholesale_reservation', 'stock_history', 'return_receipt')
                ),
                DROP CONSTRAINT partner_stock_cost_lots_transfer_has_warehouse,
                DROP CONSTRAINT partner_stock_cost_lots_transfer_names_its_lots,
                DROP CONSTRAINT partner_stock_cost_lots_provenance_known,
                ADD CONSTRAINT partner_stock_cost_lots_provenance_known CHECK (
                    provenance IN ('purchase', 'opening', 'adjustment')
                );
        SQL);

        Schema::table('partner_stock_lot_movements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('partner_stock_transfer_id');
        });

        Schema::table('partner_stock_cost_lots', function (Blueprint $table) {
            $table->dropIndex(['origin_lot_id']);
            $table->dropConstrainedForeignId('origin_lot_id');
            $table->dropConstrainedForeignId('transferred_from_lot_id');
        });

        Schema::dropIfExists('partner_stock_transfers');
    }

    /**
     * @param  list<literal-string>  $columns
     * @return literal-string
     */
    private function columns(array $columns): string
    {
        return implode(', ', $columns);
    }

    /**
     * @param  list<literal-string>  $columns
     * @return literal-string
     */
    private function arguments(array $columns): string
    {
        return implode(', ', array_map(fn (string $column) => "'{$column}'", $columns));
    }
};
