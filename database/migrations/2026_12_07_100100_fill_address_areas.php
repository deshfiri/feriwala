<?php

use App\Domain\Location\Actions\ImportAddressAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Fills the District → Area list (D46) where the location directory is already
 * loaded. A new installation loads both from its seeder.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('bd_locations')->where('type', 'district')->exists()) {
            app(ImportAddressAreas::class)->handle();
        }
    }

    public function down(): void
    {
        // The tables go with the migration that made them.
    }
};
