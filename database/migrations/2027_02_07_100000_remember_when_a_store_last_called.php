<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a partner's storefront last called the API successfully (2026-12-18).
 *
 * A call the API answered is proof the store is connected. Health used to be
 * read from webhook deliveries alone, so a store that was working but quiet, or
 * one whose webhooks had once failed, read as failing for good.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->timestamp('last_api_seen_at')->nullable();
        });

        // Started from the last call each website's credentials already
        // recorded, so a store that calls every minute does not read as
        // silent for its first minutes after this ships.
        DB::statement(<<<'SQL'
            UPDATE websites
            SET last_api_seen_at = used.last_used_at
            FROM (
                SELECT website_id, MAX(last_used_at) AS last_used_at
                FROM website_credentials
                WHERE last_used_at IS NOT NULL
                GROUP BY website_id
            ) AS used
            WHERE used.website_id = websites.id
            SQL);
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn('last_api_seen_at');
        });
    }
};
