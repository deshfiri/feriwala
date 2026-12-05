<?php

use App\Domain\Location\Actions\ImportAddressAreas;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The address list as the Project Owner gave it, exactly: each of its names an
 * area of its own (15 were left as another area's old spelling), no spelling
 * shared by two areas, and the older list's audit notes cleared. Area ids are
 * kept; nothing is deleted.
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
