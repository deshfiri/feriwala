<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which closed website a new one took the place of (2026-12-18).
 *
 * A partner who closed a website and opened another lost every product they
 * had published on it. The new website now carries them over, and needs to
 * know where from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->foreignId('replaces_website_id')->nullable()->constrained('websites')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropConstrainedForeignId('replaces_website_id');
        });
    }
};
