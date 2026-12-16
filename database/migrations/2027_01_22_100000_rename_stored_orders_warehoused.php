<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * "Stored" reads "Warehoused" (Project Owner, 2026-12-16).
 *
 * Only the word changes: the status keeps its code, `stored`. The table repeats
 * the label the application shows, so the two are changed together.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->rename('Warehoused');
    }

    public function down(): void
    {
        $this->rename('Stored at Banij Warehouse');
    }

    private function rename(string $label): void
    {
        DB::table('order_statuses')
            ->where('code', 'stored')
            ->update(['label' => $label, 'updated_at' => now()]);
    }
};
