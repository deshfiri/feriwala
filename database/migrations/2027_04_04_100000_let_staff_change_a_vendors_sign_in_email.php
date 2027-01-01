<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Staff may correct a Vendor's sign-in email, as they may a partner's (D163).
 * The new one is verified before the Vendor goes on. The public ID and the
 * reference stay locked.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS suppliers_locked_columns ON suppliers;

            CREATE TRIGGER suppliers_locked_columns
                BEFORE UPDATE OF public_id, reference ON suppliers
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('public_id', 'reference');
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS suppliers_locked_columns ON suppliers;

            CREATE TRIGGER suppliers_locked_columns
                BEFORE UPDATE OF public_id, reference, email ON suppliers
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked('public_id', 'reference', 'email');
        SQL);
    }
};
