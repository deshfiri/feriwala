<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a store's hosting lacks for it to update itself (a PHP extension, a
 * folder it may not write), as the store last said when it asked for updates.
 * Null for a store too old to say.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_installations', function (Blueprint $table) {
            $table->json('needs')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('store_installations', function (Blueprint $table) {
            $table->dropColumn('needs');
        });
    }
};
