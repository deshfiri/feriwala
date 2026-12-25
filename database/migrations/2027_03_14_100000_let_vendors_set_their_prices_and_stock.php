<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vendors set their own supply price and stock (D131, release 1).
 *
 * - A price version can now be written by the vendor itself:
 *   `changed_by_supplier_id` names it, as `changed_by` names a staff member.
 *   History stays append-only.
 * - A vendor can mark an offer unavailable for supply without staff
 *   suspending it (`is_available`); unavailable offers take no new allocation.
 * - A vendor's own stock count is a movement of its own (`supplier_update`).
 *   A pending request it replaces is closed as `superseded`, so a stale staff
 *   approval can never overwrite the count the vendor gave later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_offer_price_changes', function (Blueprint $table) {
            $table->foreignId('changed_by_supplier_id')->nullable()->after('changed_by')->constrained('suppliers')->restrictOnDelete();
        });

        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->boolean('is_available')->default(true)->after('status');
            $table->timestamp('availability_changed_at')->nullable()->after('is_available');
        });

        DB::unprepared(<<<'SQL'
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

            ALTER TABLE supplier_stock_updates
                DROP CONSTRAINT supplier_stock_updates_status_known;

            ALTER TABLE supplier_stock_updates
                ADD CONSTRAINT supplier_stock_updates_status_known CHECK (
                    status IN ('pending', 'approved', 'rejected', 'superseded')
                );
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            ALTER TABLE supplier_stock_updates
                DROP CONSTRAINT supplier_stock_updates_status_known;

            ALTER TABLE supplier_stock_updates
                ADD CONSTRAINT supplier_stock_updates_status_known CHECK (
                    status IN ('pending', 'approved', 'rejected')
                );

            ALTER TABLE supplier_stock_movements
                DROP CONSTRAINT supplier_stock_movements_source_known;

            ALTER TABLE supplier_stock_movements
                ADD CONSTRAINT supplier_stock_movements_source_known CHECK (
                    source IN (
                        'initial', 'supplier_update_approved', 'staff_adjustment',
                        'reservation', 'reservation_committed', 'reservation_released',
                        'reservation_expired', 'delivered', 'return_received'
                    )
                );
        SQL);

        Schema::table('supplier_offers', function (Blueprint $table) {
            $table->dropColumn(['is_available', 'availability_changed_at']);
        });

        Schema::table('supplier_offer_price_changes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('changed_by_supplier_id');
        });
    }
};
