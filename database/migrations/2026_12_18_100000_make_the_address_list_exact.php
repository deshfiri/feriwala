<?php

use App\Domain\Location\Actions\ImportAddressAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The address list as the Project Owner gave it: each of its names an area of
 * its own, except 15 wrong spellings of places it also has (Bogra Sadar for
 * Bogura Sadar), which are merged into the right one and still find it; no
 * spelling shared by two areas; the older list's audit notes cleared. Area ids
 * are kept; nothing is deleted.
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
        // The areas added are kept: addresses may already name them.
    }
};
