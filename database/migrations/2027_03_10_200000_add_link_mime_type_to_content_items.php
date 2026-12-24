<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A picture can be released by its address on another website, as a video can
 * (Project Owner, 2026-12-24; D123). Banij keeps the address, never the picture,
 * and remembers what the address gave when it was checked: JPG, PNG or WebP. That
 * names the file a Partner downloads, and tells a picture's link from any other.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->string('link_mime_type', 32)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('content_items', function (Blueprint $table) {
            $table->dropColumn('link_mime_type');
        });
    }
};
