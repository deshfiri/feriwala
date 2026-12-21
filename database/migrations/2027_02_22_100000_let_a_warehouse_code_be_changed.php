<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A warehouse's code may now be edited (D89). P3-22 fixed it once saved
 * because it is printed on labels and pick lists; the owner wants to correct
 * one. Nothing looks a warehouse up by its code — every reference is the row
 * id — and a shipment label keeps the code it printed in its own column, so
 * only `code` is released. `public_id` stays locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS warehouses_locked_columns ON warehouses;

            CREATE TRIGGER warehouses_locked_columns
                BEFORE UPDATE OF public_id ON warehouses
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('public_id');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS warehouses_locked_columns ON warehouses;

            CREATE TRIGGER warehouses_locked_columns
                BEFORE UPDATE OF public_id, code ON warehouses
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('public_id', 'code');
        SQL);
    }
};
