<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Money defaults are written as two-decimal Taka literals (D26). These four were
 * created with a bare `0`; the value is the same, only the declared default changes.
 */
return new class extends Migration
{
    /** @var list<string> */
    private array $columns = ['legacy_credited_amount', 'released_amount', 'reversed_amount', 'topped_up_amount'];

    public function up(): void
    {
        foreach ($this->columns as $column) {
            DB::statement("ALTER TABLE partner_storefront_profits ALTER COLUMN {$column} SET DEFAULT 0.00");
        }
    }

    public function down(): void
    {
        foreach ($this->columns as $column) {
            DB::statement("ALTER TABLE partner_storefront_profits ALTER COLUMN {$column} SET DEFAULT 0");
        }
    }
};
