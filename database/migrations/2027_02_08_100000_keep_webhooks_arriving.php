<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What it takes for a partner's store to keep receiving updates (D85).
 *
 * - The endpoint remembers when its store took an update signed with the
 *   previous secret, because it never changed to the new one, and when the new
 *   one was last tried; until the store takes the new one, it is sent the old.
 * - The website remembers what is wrong with its webhook in one word (its
 *   secret does not match, it moved, it is blocked, ...), since when, and the
 *   detail a person needs (where it moved to, what answered).
 * - Each attempt's log keeps where a store said it moved to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('website_webhook_endpoints', function (Blueprint $table) {
            $table->timestamp('store_on_previous_secret_since')->nullable();
            $table->timestamp('current_secret_tried_at')->nullable();
        });

        Schema::table('websites', function (Blueprint $table) {
            $table->string('connection_problem', 32)->nullable();
            $table->timestamp('connection_problem_since')->nullable();
            $table->string('connection_problem_detail', 300)->nullable();
        });

        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->string('response_location', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('webhook_logs', function (Blueprint $table) {
            $table->dropColumn('response_location');
        });

        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['connection_problem', 'connection_problem_since', 'connection_problem_detail']);
        });

        Schema::table('website_webhook_endpoints', function (Blueprint $table) {
            $table->dropColumn(['store_on_previous_secret_since', 'current_secret_tried_at']);
        });
    }
};
