<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Every time an order's invoice or shipping label was printed, by whom, and in
 * which print job — so the order list can tell printed from not yet printed,
 * and a reprint is one more row, never a changed one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_prints', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->string('kind', 16);
            $table->ulid('batch');
            $table->foreignId('printed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('printed_at');

            $table->index(['order_id', 'kind']);
            $table->index('batch');
        });

        DB::unprepared(<<<'SQL'
            ALTER TABLE order_prints
                ADD CONSTRAINT order_prints_kind_known CHECK (kind IN ('invoice', 'label'));

            CREATE OR REPLACE FUNCTION feriwala_order_print_is_append_only() RETURNS trigger AS $$
            BEGIN
                RAISE EXCEPTION 'an order print is never changed or deleted; a reprint is another row'
                    USING ERRCODE = 'integrity_constraint_violation';
            END;
            $$ LANGUAGE plpgsql;

            CREATE TRIGGER order_prints_no_update
                BEFORE UPDATE ON order_prints
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_print_is_append_only();

            CREATE TRIGGER order_prints_no_delete
                BEFORE DELETE ON order_prints
                FOR EACH ROW EXECUTE FUNCTION feriwala_order_print_is_append_only();
        SQL);
    }

    public function down(): void
    {
        DB::unprepared(<<<'SQL'
            DROP TRIGGER IF EXISTS order_prints_no_delete ON order_prints;
            DROP TRIGGER IF EXISTS order_prints_no_update ON order_prints;
            DROP FUNCTION IF EXISTS feriwala_order_print_is_append_only();
        SQL);

        Schema::dropIfExists('order_prints');
    }
};
