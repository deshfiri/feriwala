<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\PermissionRegistrar;

/**
 * "Dropshipping" is called Partner Selling everywhere (Project Owner,
 * 2026-12-22): in the columns, in the values kept in them and in the
 * permission names. The earlier migrations now say Partner Selling, so a new
 * database never has the old name; this renames it where it was made before.
 *
 * The product status history is append-only. Its rows say the same thing as
 * before, by the new name, so they are renamed with its guard set aside for
 * this statement alone. The activity log is not touched: it keeps the words
 * used at the time.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('products', 'dropshipping_status')) {
            DB::statement('ALTER TABLE products DROP CONSTRAINT IF EXISTS products_dropshipping_status_known');
            DB::statement('ALTER TABLE products RENAME COLUMN dropshipping_status TO partner_selling_status');
            DB::statement('ALTER INDEX IF EXISTS products_status_dropshipping_status_index RENAME TO products_status_partner_selling_status_index');
            DB::statement("ALTER TABLE products ALTER COLUMN partner_selling_status SET DEFAULT 'partner_selling_disabled'");
            DB::statement("UPDATE products SET partner_selling_status = replace(partner_selling_status, 'dropshipping_', 'partner_selling_')");
            DB::statement("ALTER TABLE products ADD CONSTRAINT products_partner_selling_status_known CHECK (partner_selling_status IN ('partner_selling_enabled', 'partner_selling_disabled'))");
        }

        if (Schema::hasColumn('supplier_offers', 'dropshipping_enabled')) {
            DB::statement('ALTER TABLE supplier_offers RENAME COLUMN dropshipping_enabled TO partner_selling_enabled');
        }

        DB::statement('ALTER TABLE product_status_history DISABLE TRIGGER product_status_history_guard_update');
        DB::statement("UPDATE product_status_history SET
            axis = CASE WHEN axis = 'dropshipping' THEN 'partner_selling' ELSE axis END,
            from_status = replace(from_status, 'dropshipping_', 'partner_selling_'),
            to_status = replace(to_status, 'dropshipping_', 'partner_selling_')
            WHERE axis = 'dropshipping' OR from_status LIKE 'dropshipping\\_%' OR to_status LIKE 'dropshipping\\_%'");
        DB::statement('ALTER TABLE product_status_history ENABLE TRIGGER product_status_history_guard_update');

        DB::statement("UPDATE permissions SET name = 'partner_selling.' || substr(name, length('dropshipping.') + 1) WHERE name LIKE 'dropshipping.%'");
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        DB::statement("UPDATE package_features SET feature = 'partner_selling_enabled' WHERE feature = 'dropshipping_enabled'");

        // What a subscription was sold with: the same terms, under the new name.
        DB::statement("UPDATE user_packages SET terms = jsonb_set(terms::jsonb #- '{features,dropshipping_enabled}', '{features,partner_selling_enabled}', terms::jsonb #> '{features,dropshipping_enabled}')::json
            WHERE terms::jsonb #> '{features,dropshipping_enabled}' IS NOT NULL");

        $this->sayWhatIsLeft();
    }

    public function down(): void
    {
        // A rename of words, not of meaning: nothing to put back.
    }

    /**
     * Anything else still holding the old name, outside the activity log, is
     * named in the deploy's output, so it is found rather than assumed away.
     */
    protected function sayWhatIsLeft(): void
    {
        $columns = DB::select("select table_name, column_name from information_schema.columns
            where table_schema = current_schema() and data_type in ('character varying', 'text', 'json', 'jsonb')
            and table_name not in ('audit_logs', 'migrations') and table_name not like 'telescope%' and table_name not like 'pulse%'");

        foreach ($columns as $column) {
            $count = DB::scalar(sprintf('select count(*) from "%s" where "%s"::text ilike %s', $column->table_name, $column->column_name, "'%dropship%'"));

            if ($count > 0) {
                echo "Still says dropshipping: {$column->table_name}.{$column->column_name} ({$count})".PHP_EOL;
            }
        }
    }
};
