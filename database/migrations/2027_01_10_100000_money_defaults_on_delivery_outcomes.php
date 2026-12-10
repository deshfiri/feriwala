<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The delivery-outcome money columns (D55, D56) default to a plain two-decimal
 * literal, `0.00`, like every other money column, instead of `'0'::numeric`.
 * The value is the same; only how the schema states it changes.
 */
return new class extends Migration
{
    /** @var array<string, list<string>> */
    private const COLUMNS = [
        'order_delivery_outcomes' => ['original_cod_amount', 'cod_adjustment_amount', 'original_delivery_charge', 'return_charge_amount'],
        'order_redeliveries' => ['charge_amount'],
    ];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} SET DEFAULT 0.00");
            }
        }
    }

    public function down(): void
    {
        foreach (self::COLUMNS as $table => $columns) {
            foreach ($columns as $column) {
                DB::statement("ALTER TABLE {$table} ALTER COLUMN {$column} SET DEFAULT 0");
            }
        }
    }
};
