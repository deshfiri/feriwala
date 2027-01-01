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
        $this->lock(['public_id', 'reference']);
    }

    public function down(): void
    {
        $this->lock(['public_id', 'reference', 'email']);
    }

    /**
     * @param  list<string>  $columns
     */
    private function lock(array $columns): void
    {
        $of = implode(', ', $columns);
        $arguments = "'".implode("', '", $columns)."'";

        DB::unprepared(<<<SQL
            DROP TRIGGER IF EXISTS suppliers_locked_columns ON suppliers;

            CREATE TRIGGER suppliers_locked_columns
                BEFORE UPDATE OF {$of} ON suppliers
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked({$arguments});
        SQL);
    }
};
