<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A due Banij adds by hand (D122): what a Partner owes that no order raised.
 *
 * It is one more kind of payable, so it is taken from the wallet the same way
 * as a sale below its wholesale price: as money arrives, in part when there is
 * not enough, never below zero. It names no order; it names why, who added it,
 * and the key of the click that added it, so pressing twice adds it once. None
 * of that changes afterwards. Staff can only lower or cancel what is still owed,
 * and that is an entry, never an edit.
 */
return new class extends Migration
{
    private const LOCKED = ['public_id', 'reference', 'business_account_id', 'order_id', 'kind', 'currency_code', 'original_amount', 'details'];

    private const LOCKED_NOW = [...self::LOCKED, 'reason', 'staff_reference', 'raised_by_id', 'idempotency_key'];

    public function up(): void
    {
        Schema::table('partner_payables', function (Blueprint $table): void {
            $table->text('reason')->nullable()->after('details');
            $table->string('staff_reference', 64)->nullable()->after('reason');
            $table->foreignId('raised_by_id')->nullable()->after('staff_reference')->constrained('users')->restrictOnDelete();
            $table->string('idempotency_key', 128)->nullable()->unique()->after('raised_by_id');
        });

        DB::unprepared(<<<SQL
            ALTER TABLE partner_payables ALTER COLUMN order_id DROP NOT NULL;

            ALTER TABLE partner_payables
                DROP CONSTRAINT partner_payables_kind_known,
                ADD CONSTRAINT partner_payables_kind_known CHECK (kind IN ('wholesale_shortfall', 'manual_due')),
                ADD CONSTRAINT partner_payables_kind_shape CHECK (
                    (kind = 'wholesale_shortfall' AND order_id IS NOT NULL)
                    OR (kind = 'manual_due' AND order_id IS NULL AND reason IS NOT NULL AND raised_by_id IS NOT NULL AND idempotency_key IS NOT NULL)
                );

            DROP TRIGGER partner_payables_locked_columns ON partner_payables;
            CREATE TRIGGER partner_payables_locked_columns
                BEFORE UPDATE OF {$this->columns(self::LOCKED_NOW)} ON partner_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked({$this->arguments(self::LOCKED_NOW)});
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<SQL
            DROP TRIGGER partner_payables_locked_columns ON partner_payables;
            CREATE TRIGGER partner_payables_locked_columns
                BEFORE UPDATE OF {$this->columns(self::LOCKED)} ON partner_payables
                FOR EACH ROW EXECUTE FUNCTION feriwala_catalogue_columns_are_locked({$this->arguments(self::LOCKED)});

            ALTER TABLE partner_payables
                DROP CONSTRAINT partner_payables_kind_shape,
                DROP CONSTRAINT partner_payables_kind_known,
                ADD CONSTRAINT partner_payables_kind_known CHECK (kind IN ('wholesale_shortfall'));
        SQL);

        // Only once no manual due is left: going back is for a database that never used them.
        DB::statement('ALTER TABLE partner_payables ALTER COLUMN order_id SET NOT NULL');

        Schema::table('partner_payables', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('raised_by_id');
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['reason', 'staff_reference', 'idempotency_key']);
        });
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
