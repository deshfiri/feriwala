<?php

use App\Domain\Order\Enums\OrderStage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store at Banij Warehouse, or deliver to my address (D34, amended 2026-12-14
 * by the Project Owner, My Products release B).
 *
 * - `carts.destination`: the choice while checking out, so the summary is
 *   priced for it (storing has no delivery charge).
 * - `orders.wholesale_destination`: stamped once at placement and locked, as
 *   `wholesale_payment_model` is. Older orders have none and are handled as
 *   they always were.
 * - A stored purchase needs no shipping address; it still has a billing
 *   address, for its invoice and the payment.
 * - The status map gains Stored: a paid purchase kept at Banij Warehouse ends
 *   there instead of being shipped, and may still be cancelled and refunded
 *   while none of its units are used.
 *
 * Additive: no order is rewritten here.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('carts', function (Blueprint $table): void {
            $table->string('destination', 16)->nullable()->after('payment_method');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('wholesale_destination', 16)->nullable()->after('wholesale_payment_model');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE carts
                ADD CONSTRAINT carts_destination_known
                CHECK (destination IS NULL OR destination IN ('warehouse', 'address'));

            ALTER TABLE orders
                ADD CONSTRAINT orders_wholesale_destination_known
                CHECK (wholesale_destination IS NULL OR wholesale_destination IN ('warehouse', 'address'));

            CREATE TRIGGER orders_wholesale_destination_locked
                BEFORE UPDATE OF wholesale_destination ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('wholesale_destination');

            ALTER TABLE orders DROP CONSTRAINT orders_wholesale_is_complete;
            ALTER TABLE orders
                ADD CONSTRAINT orders_wholesale_is_complete CHECK (
                    source <> 'erp_wholesale' OR (
                        website_id IS NULL AND placed_by IS NOT NULL AND payment_id IS NOT NULL
                        AND idempotency_key IS NOT NULL AND billing_address IS NOT NULL
                        AND (shipping_address IS NOT NULL OR wholesale_destination IS NOT DISTINCT FROM 'warehouse')
                    )
                );
        SQL);

        $now = now();

        DB::table('order_statuses')->insertOrIgnore([
            'code' => 'stored',
            'label' => 'Stored at Banij Warehouse',
            'is_system' => true,
            'is_terminal' => false,
            'sort_order' => (int) DB::table('order_statuses')->max('sort_order') + 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ([['paid', 'stored'], ['stored', 'refund_pending']] as [$from, $to]) {
            DB::table('order_status_transitions')->insertOrIgnore([
                'from_status' => $from,
                'to_status' => $to,
                'is_system' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        // The stage list gains Stored; the check is rebuilt from the list as it is now.
        $stages = implode(', ', array_map(fn (OrderStage $stage) => "'{$stage->value}'", OrderStage::cases()));
        DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_stage_known');
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_stage_known CHECK (stage IN ({$stages}))");
    }

    public function down(): void
    {
        // System transitions are fixed by trigger and are never removed, and a
        // stored order keeps the choice it was placed with.
    }
};
