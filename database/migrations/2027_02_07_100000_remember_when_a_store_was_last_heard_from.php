<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * When a partner's storefront was last heard from, both ways (2026-12-18):
 * its last call the API answered, and the last update it took.
 *
 * Either is proof the store is connected. Health used to be read from the last
 * webhooks alone, so a store that was working but quiet, or one whose webhooks
 * had once failed, read as failing for good. Both are kept on the website
 * because its health is worked out after every delivery, and looking through
 * every delivery a busy store ever had each time would grow slower for good.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->timestamp('last_api_seen_at')->nullable();
            $table->timestamp('last_delivery_at')->nullable();
        });

        // Started from what is already recorded, so a store that calls every
        // minute does not read as silent in its first minutes after this ships.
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

        DB::statement(<<<'SQL'
            UPDATE websites
            SET last_delivery_at = taken.delivered_at
            FROM (
                SELECT website_id, MAX(delivered_at) AS delivered_at
                FROM webhook_deliveries
                WHERE state = 'delivered' AND delivered_at IS NOT NULL
                GROUP BY website_id
            ) AS taken
            WHERE taken.website_id = websites.id
            SQL);
    }

    public function down(): void
    {
        Schema::table('websites', function (Blueprint $table) {
            $table->dropColumn(['last_api_seen_at', 'last_delivery_at']);
        });
    }
};
