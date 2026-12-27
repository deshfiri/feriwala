<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * What a Partner owes Banij for an order paid to the Partner's own gateway (D36)
 * may include the order's Platform fee (D140): Banij never held the money, so the
 * fee is one more line of that bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->allow("'product_recovery', 'product_tax', 'delivery_charge', 'delivery_tax', 'platform_fee'");
    }

    public function down(): void
    {
        $this->allow("'product_recovery', 'product_tax', 'delivery_charge', 'delivery_tax'");
    }

    private function allow(string $components): void
    {
        DB::statement('ALTER TABLE order_platform_receivable_lines DROP CONSTRAINT IF EXISTS opr_lines_component_known');
        DB::statement("ALTER TABLE order_platform_receivable_lines ADD CONSTRAINT opr_lines_component_known CHECK (component IN ({$components}))");
    }
};
