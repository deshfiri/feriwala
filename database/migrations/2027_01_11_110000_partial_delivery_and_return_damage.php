<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Partial delivery and damaged returns (D65).
 *
 * - A partial delivery records how many units of each line the customer kept
 *   (`kept_quantities`, by order line id), and its acceptance is `partial`.
 * - A returned unit found damaged is charged to whoever staff say is
 *   responsible, Partner or Banij, as a `return_damage` delivery charge; the
 *   choice is kept on the returned line.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->jsonb('kept_quantities')->nullable();
        });

        Schema::table('courier_return_items', function (Blueprint $table) {
            $table->string('damage_responsibility', 16)->nullable();
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_delivery_outcomes DROP CONSTRAINT order_delivery_outcomes_acceptance_known;
            ALTER TABLE order_delivery_outcomes ADD CONSTRAINT order_delivery_outcomes_acceptance_known CHECK (
                product_acceptance IS NULL OR product_acceptance IN ('accepted', 'refused', 'partial')
            );
            ALTER TABLE order_delivery_outcomes ADD CONSTRAINT order_delivery_outcomes_kept_only_when_partial CHECK (
                kept_quantities IS NULL OR outcome = 'partially_delivered'
            );

            ALTER TABLE order_delivery_charges DROP CONSTRAINT order_delivery_charges_kind_known;
            ALTER TABLE order_delivery_charges ADD CONSTRAINT order_delivery_charges_kind_known CHECK (
                kind IN ('delivery_shortfall', 'return_charge', 'cod_shortfall', 'redelivery', 'return_damage')
            );

            ALTER TABLE courier_return_items ADD CONSTRAINT courier_return_items_damage_responsibility_known CHECK (
                damage_responsibility IS NULL OR damage_responsibility IN ('partner', 'banij')
            );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE courier_return_items DROP CONSTRAINT IF EXISTS courier_return_items_damage_responsibility_known;
            ALTER TABLE order_delivery_charges DROP CONSTRAINT order_delivery_charges_kind_known;
            ALTER TABLE order_delivery_charges ADD CONSTRAINT order_delivery_charges_kind_known CHECK (
                kind IN ('delivery_shortfall', 'return_charge', 'cod_shortfall', 'redelivery')
            );
            ALTER TABLE order_delivery_outcomes DROP CONSTRAINT IF EXISTS order_delivery_outcomes_kept_only_when_partial;
            ALTER TABLE order_delivery_outcomes DROP CONSTRAINT order_delivery_outcomes_acceptance_known;
            ALTER TABLE order_delivery_outcomes ADD CONSTRAINT order_delivery_outcomes_acceptance_known CHECK (
                product_acceptance IS NULL OR product_acceptance IN ('accepted', 'refused')
            );
        SQL);

        Schema::table('courier_return_items', function (Blueprint $table) {
            $table->dropColumn('damage_responsibility');
        });

        Schema::table('order_delivery_outcomes', function (Blueprint $table) {
            $table->dropColumn('kept_quantities');
        });
    }
};
