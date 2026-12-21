<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Content put out for several products at once is a release for each of them
 * (D92). This is what they share, so a partner is told of them once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('content_releases', function (Blueprint $table) {
            $table->uuid('batch')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('content_releases', function (Blueprint $table) {
            $table->dropColumn('batch');
        });
    }
};
