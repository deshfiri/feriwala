<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A business's own logo, shown beside its name in the partner panel. One
 * managed file, stored where every managed file goes (R2 when it is on).
 * Without one, the panel shows the plain building mark.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->foreignId('logo_stored_file_id')->nullable()->constrained('stored_files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('business_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('logo_stored_file_id');
        });
    }
};
