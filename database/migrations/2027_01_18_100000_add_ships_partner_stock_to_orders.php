<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Send my stock to me" (My Products release C2, 2026-12-15): a wholesale order
 * that ships units of the Partner's own stock to their address, paid for its
 * delivery charge only. Marked once at placement and locked, as the order's
 * other placement-time choices are. Every other order is false.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->boolean('ships_partner_stock')->default(false)->after('wholesale_destination');
        });

        DB::unprepared(<<<'SQL'
            CREATE TRIGGER orders_ships_partner_stock_locked
                BEFORE UPDATE OF ships_partner_stock ON orders
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('ships_partner_stock');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared('DROP TRIGGER IF EXISTS orders_ships_partner_stock_locked ON orders;');

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('ships_partner_stock');
        });
    }
};
