<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Store updates by release and on request (D51, extends D49).
 *
 * A version is released once it has been tried; from then on every store that
 * updates automatically gets it, and a partner may take it when they choose.
 * Several sendings can run side by side, so the "one at a time" rule moves from
 * the sending to the store: a store is in one open update at most.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_releases', function (Blueprint $table) {
            $table->timestamp('released_at')->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('store_rollouts', function (Blueprint $table) {
            // push: staff chose the stores · release: stores that update automatically · partner: one store, on request
            $table->string('kind', 12)->default('push');
            $table->index(['kind', 'status']);
        });

        DB::statement('DROP INDEX IF EXISTS store_rollouts_one_open');
        DB::statement("CREATE UNIQUE INDEX store_updates_one_open_per_store ON store_updates (website_id) WHERE status IN ('waiting', 'asked', 'working')");

        Schema::table('websites', function (Blueprint $table) {
            $table->boolean('store_auto_update')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('store_auto_update');
        });

        DB::statement('DROP INDEX IF EXISTS store_updates_one_open_per_store');

        Schema::table('store_rollouts', function (Blueprint $table) {
            $table->dropIndex(['kind', 'status']);
            $table->dropColumn('kind');
        });

        Schema::table('store_releases', function (Blueprint $table) {
            $table->dropConstrainedForeignId('released_by');
            $table->dropColumn('released_at');
        });
    }
};
