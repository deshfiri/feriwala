<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A login's own profile photo (partners and platform staff alike): one managed
 * file, stored where every managed file goes (R2 when it is on). Removing the
 * file leaves the person with their initials.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('avatar_stored_file_id')->nullable()->constrained('stored_files')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('avatar_stored_file_id');
        });
    }
};
